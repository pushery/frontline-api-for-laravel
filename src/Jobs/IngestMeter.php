<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Jobs;

use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Date;
use Pushery\FrontlineApi\Exceptions\MeterBatchRefused;
use Pushery\FrontlineApi\Jobs\Concerns\EndsItsUniqueLock;
use Pushery\FrontlineApi\Meter\CountAddition;
use Pushery\FrontlineApi\Meter\MeterBatch;
use Pushery\FrontlineApi\Meter\MeterBoot;
use Pushery\FrontlineApi\Meter\MeterEntry;
use Pushery\FrontlineApi\Meter\MeterStream;
use Pushery\FrontlineApi\Models\MeterCount;
use Pushery\FrontlineApi\Sheets\SheetStore;
use Pushery\FrontlineApi\Support\StoredTime;

/**
 * Reads the meter stream the gateways fill and adds the counts of every batch in it to the counts
 * table, each batch exactly once.
 *
 * A round locks the row of the stream's position in `frontline_meter_reads`, reads the entries after
 * that position, and writes their counts, the highest batch number read per start of a gateway and
 * the new position in one transaction. A second run waits for the lock and reads on from where the
 * first one stopped. A batch read again, as after a position that went back, stands at or below the
 * number its gateway's start reached and adds nothing. A gap in the numbers is recorded as lost
 * batches. An entry that is no meter batch this package reads, such as one of a newer protocol, is
 * discarded and counted with its reason. The reason names the rule the entry breaks, and of its
 * content no more than its protocol as a whole number. A key the gateway never authenticated is
 * counted without its key and sheet, so keys a client makes up cannot grow the table.
 *
 * The package runs the job every minute.
 */
final class IngestMeter implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use EndsItsUniqueLock;
    use Queueable;

    /**
     * The stream entries one round reads and counts in one transaction.
     */
    public const int ENTRIES_PER_ROUND = 100;

    /**
     * The rounds one run takes at most; what is left waits for the next run.
     */
    public const int ROUNDS_PER_RUN = 50;

    /**
     * The columns that identify a row of the counts table.
     */
    private const array IDENTITY = ['minute', 'sheet', 'key_id', 'route', 'operation', 'outcome', 'status_class', 'duration', 'reason'];

    /**
     * The rows one statement writes, well below the bound parameters every engine accepts.
     */
    private const int ROWS_PER_STATEMENT = 500;

    /**
     * The outcomes only a request whose key the gateway authenticated has. A key that comes with one
     * of them is a key of the application's sheets.
     */
    private const array AUTHENTICATED = ['forwarded', 'cached', 'forbidden'];

    public function handle(Repository $config, RedisFactory $redis): void
    {
        $store = SheetStore::fromConfig($config, $redis);
        $stream = $store->meter();
        $counts = MeterCount::resolve();
        $connection = $counts->getConnection();

        for ($round = 1; $round <= self::ROUNDS_PER_RUN; $round++) {
            if ($this->round($connection, $counts->getTable(), $store, $stream) < self::ENTRIES_PER_ROUND) {
                break;
            }
        }

        $days = $config->get('frontline-api.meter.retention_days');

        $this->scoped($connection, 'frontline_meter_boots', $store)
            ->where('read_at', '<', StoredTime::of($connection, Date::now()->subDays(is_int($days) && $days >= 1 ? $days : MeterCount::DEFAULT_RETENTION_DAYS)))
            ->delete();
    }

    /**
     * Reads the entries after the stream's position and counts them, in one transaction.
     *
     * @return int the entries read
     */
    private function round(Connection $connection, string $table, SheetStore $store, MeterStream $stream): int
    {
        return $connection->transaction(function (Connection $connection) use ($table, $store, $stream): int {
            $now = Date::now()->toDateTimeImmutable();
            $connection->table('frontline_meter_reads')->insertOrIgnore([
                'product' => $store->product,
                'environment' => $store->environment,
                'position' => MeterStream::START,
                'discarded' => 0,
            ]);

            $read = $this->scoped($connection, 'frontline_meter_reads', $store)->lockForUpdate()->first(['position', 'discarded']);
            $position = $read->position ?? null;
            $entries = $stream->after(is_string($position) && MeterStream::isPosition($position) ? $position : MeterStream::START, self::ENTRIES_PER_ROUND);
            $boots = [];
            $tally = [];
            $discarded = 0;
            $reason = '';

            foreach ($entries as $id => $payload) {
                try {
                    $batch = MeterBatch::read($payload, $store->product, $store->environment);
                } catch (MeterBatchRefused $refusal) {
                    $discarded++;
                    $reason = 'Entry '.$id.': '.$refusal->getMessage();

                    continue;
                }

                $boot = $boots[$batch->gateway."\n".$batch->boot] ??= $this->boot($connection, $store, $batch);

                if (! $boot->take($batch->batch, $now)) {
                    continue;
                }

                foreach ($batch->entries as $entry) {
                    $identity = $entry->identity();
                    $tally[$identity] = [$entry, ($tally[$identity][1] ?? 0) + $entry->count];
                }
            }

            $this->count($connection, $table, $this->withoutUnprovenKeys($connection, $table, $tally));

            foreach ($boots as $boot) {
                $this->record($connection, $store, $boot, $now);
            }

            $update = ['read_at' => StoredTime::of($connection, $now)];
            $last = array_key_last($entries);

            if ($last !== null) {
                $update['position'] = $last;
            }

            if ($discarded > 0) {
                $before = $read->discarded ?? null;
                $update['discarded'] = (is_numeric($before) ? (int) $before : 0) + $discarded;
                $update['discarded_reason'] = substr($reason, 0, 255);
                $update['discarded_at'] = StoredTime::of($connection, $now);
            }

            $this->scoped($connection, 'frontline_meter_reads', $store)->update($update);

            return count($entries);
        });
    }

    /**
     * The tally with every key the gateway never authenticated counted under an empty key and sheet.
     *
     * A key reaches the stream whenever its credential has the form and the checksum of a key, which a
     * client can compute without holding one, so a row for each such key would let anyone grow the
     * counts table without bound. An entry keeps its key where the key comes with an outcome only an
     * authenticated request has, in this round or in a row counted before; every other entry is
     * counted without its key and sheet, in one row per minute, route and outcome. A key of the
     * application's sheets whose first requests all fail its authentication is counted that way too.
     *
     * @param  array<string, array{0: MeterEntry, 1: int}>  $tally
     * @return array<string, array{0: MeterEntry, 1: int}>
     */
    private function withoutUnprovenKeys(Connection $connection, string $table, array $tally): array
    {
        $proven = [];
        $unproven = [];

        foreach ($tally as [$entry]) {
            if ($entry->keyId === '') {
                continue;
            }

            $key = $entry->sheet."\n".$entry->keyId;

            if ($this->authenticated($entry->outcome, $entry->reason)) {
                $proven[$key] = true;
            } else {
                $unproven[$key] = [$entry->sheet, $entry->keyId];
            }
        }

        foreach (array_chunk(array_diff_key($unproven, $proven), self::ROWS_PER_STATEMENT) as $chunk) {
            $rows = $connection->table($table)
                ->whereIn('sheet', array_values(array_unique(array_column($chunk, 0))))
                ->whereIn('key_id', array_values(array_unique(array_column($chunk, 1))))
                ->where(static fn (Builder $query): Builder => $query->whereIn('outcome', self::AUTHENTICATED)
                    ->orWhere(static fn (Builder $query): Builder => $query->where('outcome', 'would_refuse')->where('reason', 'forbidden')))
                ->distinct()
                ->get(['sheet', 'key_id']);

            foreach ($rows as $row) {
                $sheet = $row->sheet ?? null;
                $keyId = $row->key_id ?? null;

                if (is_string($sheet) && is_string($keyId)) {
                    $proven[$sheet."\n".$keyId] = true;
                }
            }
        }

        $counted = [];

        foreach ($tally as [$entry, $count]) {
            if ($entry->keyId !== '' && ! isset($proven[$entry->sheet."\n".$entry->keyId])) {
                $entry = new MeterEntry($entry->minute, '', '', $entry->route, $entry->operation, $entry->outcome, $entry->statusClass, $entry->duration, $entry->reason, $entry->count);
            }

            $identity = $entry->identity();
            $counted[$identity] = [$entry, ($counted[$identity][1] ?? 0) + $count];
        }

        return $counted;
    }

    /**
     * Whether an outcome takes a request whose key the gateway authenticated: forwarded, answered from
     * the cache or refused for an ability the key lacks, and in observe mode one that would have been
     * refused for that ability. A rate limit is no proof: a gateway answers a client that sends too
     * many keys it does not know with one as well.
     */
    private function authenticated(string $outcome, string $reason): bool
    {
        return in_array($outcome, self::AUTHENTICATED, true) || ($outcome === 'would_refuse' && $reason === 'forbidden');
    }

    /**
     * Adds the counts to their rows: an identity seen for the first time takes its count, and one
     * that has a row adds it to the count there. One statement adds one count to every row it finds,
     * so the rows are written in groups of the same count, with an expression every engine reads
     * alike.
     *
     * @param  array<string, array{0: MeterEntry, 1: int}>  $tally
     */
    private function count(Connection $connection, string $table, array $tally): void
    {
        $groups = [];

        foreach ($tally as [$entry, $count]) {
            $groups[$count][] = [
                'minute' => StoredTime::of($connection, $entry->minute),
                'sheet' => $entry->sheet,
                'key_id' => $entry->keyId,
                'route' => $entry->route,
                'operation' => $entry->operation,
                'outcome' => $entry->outcome,
                'status_class' => $entry->statusClass,
                'duration' => $entry->duration,
                'reason' => $entry->reason,
                'count' => $count,
            ];
        }

        foreach ($groups as $count => $rows) {
            foreach (array_chunk($rows, self::ROWS_PER_STATEMENT) as $chunk) {
                $connection->table($table)->upsert($chunk, self::IDENTITY, ['count' => new CountAddition($table, $count)]);
            }
        }
    }

    /**
     * The batches read since the start of the batch's gateway, as the database records them.
     */
    private function boot(Connection $connection, SheetStore $store, MeterBatch $batch): MeterBoot
    {
        $row = $this->scoped($connection, 'frontline_meter_boots', $store)
            ->where('gateway', $batch->gateway)
            ->where('boot', $batch->boot)
            ->first(['batch', 'lost', 'lost_at']);

        if ($row === null) {
            return new MeterBoot($batch->gateway, $batch->boot, false);
        }

        $number = $row->batch ?? null;
        $lost = $row->lost ?? null;
        $lostAt = $row->lost_at ?? null;

        return new MeterBoot(
            $batch->gateway,
            $batch->boot,
            true,
            is_numeric($number) ? (int) $number : 0,
            is_numeric($lost) ? (int) $lost : 0,
            is_string($lostAt) ? StoredTime::read($lostAt) : null,
        );
    }

    private function record(Connection $connection, SheetStore $store, MeterBoot $boot, DateTimeInterface $now): void
    {
        if (! $boot->taken) {
            return;
        }

        $values = [
            'batch' => $boot->batch,
            'lost' => $boot->lost,
            'lost_at' => $boot->lostAt instanceof DateTimeImmutable ? StoredTime::of($connection, $boot->lostAt) : null,
            'read_at' => StoredTime::of($connection, $now),
        ];

        if ($boot->recorded) {
            $this->scoped($connection, 'frontline_meter_boots', $store)->where('gateway', $boot->gateway)->where('boot', $boot->boot)->update($values);

            return;
        }

        $connection->table('frontline_meter_boots')->insert([
            'product' => $store->product,
            'environment' => $store->environment,
            'gateway' => $boot->gateway,
            'boot' => $boot->boot,
            ...$values,
        ]);
    }

    private function scoped(Connection $connection, string $table, SheetStore $store): Builder
    {
        return $connection->table($table)->where('product', $store->product)->where('environment', $store->environment);
    }
}
