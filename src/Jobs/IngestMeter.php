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
use Pushery\FrontlineApi\Sheets\PublishedSheets;
use Pushery\FrontlineApi\Sheets\SheetStore;
use Pushery\FrontlineApi\Support\StoredTime;
use Throwable;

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
 * counted without its key and sheet, so keys a client makes up cannot grow the table, and so is a
 * key of a sheet the package has not published or has withdrawn, so that from the withdrawal of a
 * scope on no further count names it. Each key the gateway authenticated has a row in
 * `frontline_meter_keys` with the latest minute that showed it, so whether a key is proven is never
 * read from the counts. A start the job has not read within the retention of the counts is
 * forgotten, unless it is the newest start of a gateway that reports to the store.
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
     * How often the transaction of a round runs in all when it loses a deadlock.
     */
    private const int ATTEMPTS_PER_ROUND = 3;

    /**
     * The outcomes only a request whose key the gateway authenticated has. A key that comes with one
     * of them is a key of the application's sheets. The gateway forwards a request, to a backend that
     * fails as well, only once it passed every check. A refusal for the capacity of the backend is no
     * proof: the gateway refuses a body it has no memory left for the same way, in observe mode after
     * a key that failed as well.
     */
    private const array AUTHENTICATED = ['forwarded', 'cached', 'forbidden', 'backend_error'];

    /**
     * The reasons only a request whose key the gateway authenticated has, of a request observe mode
     * let through. The gateway checks the capacity of the backend after the key, and only while no
     * check before it found a reason.
     */
    private const array AUTHENTICATED_REASONS = ['forbidden', 'overloaded'];

    public function handle(Repository $config, RedisFactory $redis, PublishedSheets $sheets): void
    {
        $store = SheetStore::fromConfig($config, $redis);
        $stream = $store->meter();
        $counts = MeterCount::resolve();
        $connection = $counts->getConnection();

        for ($round = 1; $round <= self::ROUNDS_PER_RUN; $round++) {
            if ($this->round($connection, $counts->getTable(), $store, $stream, $sheets) < self::ENTRIES_PER_ROUND) {
                break;
            }
        }

        $days = $config->get('frontline-api.meter.retention_days');

        // A day of the retention counts 24 hours, whatever time zone the application runs in.
        $this->forget($connection, $store, StoredTime::of($connection, Date::now('UTC')->subDays(is_int($days) && $days >= 1 ? $days : MeterCount::DEFAULT_RETENTION_DAYS)));
    }

    /**
     * Forgets every start of a gateway the job has not read since the horizon, except the newest
     * start of each gateway that reports to the store.
     *
     * A gateway sends a batch only once it counted a request, so a gateway without requests leaves
     * its start unread for as long as it has none. Forgotten, that start would come back with its
     * next batch as one never read, and every batch before it would count as lost. A gateway that
     * runs reports to the store every minute, and of its starts only the newest can still send: the
     * boot of a start is a UUID of version 7, which sorts by the time it was made. A run that cannot
     * read the reports forgets no start.
     */
    private function forget(Connection $connection, SheetStore $store, string $horizon): void
    {
        $stale = [];

        foreach ($this->scoped($connection, 'frontline_meter_boots', $store)->where('read_at', '<', $horizon)->get(['id', 'gateway', 'boot']) as $row) {
            $id = $row->id ?? null;
            $gateway = $row->gateway ?? null;
            $boot = $row->boot ?? null;

            if (is_numeric($id) && is_string($gateway) && is_string($boot)) {
                $stale[(int) $id] = [$gateway, $boot];
            }
        }

        if ($stale === []) {
            return;
        }

        try {
            $reporting = array_keys($store->reports());
        } catch (Throwable) {
            return;
        }

        $newest = [];

        foreach (array_chunk(array_values(array_unique(array_intersect(array_column($stale, 0), $reporting))), self::ROWS_PER_STATEMENT) as $gateways) {
            foreach ($this->scoped($connection, 'frontline_meter_boots', $store)->whereIn('gateway', $gateways)->get(['gateway', 'boot']) as $row) {
                $gateway = $row->gateway ?? null;
                $boot = $row->boot ?? null;

                if (is_string($gateway) && is_string($boot)) {
                    $newest[$gateway] = max($newest[$gateway] ?? '', $boot);
                }
            }
        }

        $forgotten = array_keys(array_filter($stale, static fn (array $start): bool => ($newest[$start[0]] ?? null) !== $start[1]));

        foreach (array_chunk($forgotten, self::ROWS_PER_STATEMENT) as $ids) {
            // A round of another run may read a start in the meantime; that one stays.
            $this->scoped($connection, 'frontline_meter_boots', $store)->whereIn('id', $ids)->where('read_at', '<', $horizon)->delete();
        }
    }

    /**
     * Reads the entries after the stream's position and counts them, in one transaction.
     *
     * A transaction that loses a deadlock, as against `MeterCount::forgetScope()` deleting under a
     * sheet the job still counts, runs again from the position it had not moved, up to three times
     * in all. Besides the database it only reads the stream, so running it again does nothing twice.
     *
     * @return int the entries read
     */
    private function round(Connection $connection, string $table, SheetStore $store, MeterStream $stream, PublishedSheets $sheets): int
    {
        return $connection->transaction(function (Connection $connection) use ($table, $store, $stream, $sheets): int {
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

            $this->count($connection, $table, $this->withoutUnprovenKeys($connection, $store, $sheets, $tally));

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
        }, self::ATTEMPTS_PER_ROUND);
    }

    /**
     * The tally with every key the job does not keep counted under an empty key and sheet.
     *
     * A key reaches the stream whenever its credential has the form and the checksum of a key, which a
     * client can compute without holding one, so a row for each such key would let anyone grow the
     * counts table without bound. An entry keeps its key only while the package publishes its key
     * sheet and has not withdrawn it, and only where the key comes with an outcome only an
     * authenticated request has, in this round or in an earlier one; every other entry is counted
     * without its key and sheet, in one row per minute, route and outcome. From the withdrawal of a
     * scope on, no entry adds a row under its sheet, whenever the gateway counted it, so the counts
     * forgotten for the scope after its withdrawal stay forgotten. A key of the application's sheets
     * whose first requests all fail its authentication is counted without its key and sheet too.
     *
     * @param  array<string, array{0: MeterEntry, 1: int}>  $tally
     * @return array<string, array{0: MeterEntry, 1: int}>
     */
    private function withoutUnprovenKeys(Connection $connection, SheetStore $store, PublishedSheets $sheets, array $tally): array
    {
        $names = [];

        foreach ($tally as [$entry]) {
            if ($entry->keyId !== '') {
                $names[$entry->sheet] = $entry->sheet;
            }
        }

        $kept = $sheets->notWithdrawn($store->product, $store->environment, array_values($names));
        $keys = [];
        $shown = [];

        foreach ($tally as [$entry]) {
            if ($entry->keyId === '' || ! isset($kept[$entry->sheet])) {
                continue;
            }

            $key = $entry->sheet."\n".$entry->keyId;
            $keys[$key] = [$entry->sheet, $entry->keyId];

            if ($this->authenticated($entry->outcome, $entry->reason) && (! isset($shown[$key]) || $entry->minute > $shown[$key])) {
                $shown[$key] = $entry->minute;
            }
        }

        $proven = $this->proven($connection, $keys, $shown);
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
     * The keys the gateway authenticated, in this round or in an earlier one, each as its sheet and
     * id, after recording the proofs of this round.
     *
     * `frontline_meter_keys` holds one row per key the gateway authenticated, with the start of the
     * latest minute an outcome showed it in. The question asks that table by its unique index on
     * sheet and key, so it reads at most one row per key, however many minutes the counts hold of the
     * key. A round writes the minute of a key only where it is later than the one the table holds, so
     * a batch a gateway sends late leaves a later proof as it is.
     *
     * @param  array<string, array{0: string, 1: string}>  $keys  the keys of the tally whose sheet the job keeps
     * @param  array<string, DateTimeImmutable>  $shown  the latest minute each key of the round came in with an outcome only an authenticated request has
     * @return array<string, true>
     */
    private function proven(Connection $connection, array $keys, array $shown): array
    {
        $proven = array_fill_keys(array_keys($shown), true);
        $recorded = [];

        foreach (array_chunk($keys, self::ROWS_PER_STATEMENT) as $chunk) {
            $rows = $connection->table('frontline_meter_keys')
                ->whereIn('sheet', array_values(array_unique(array_column($chunk, 0))))
                ->whereIn('key_id', array_values(array_unique(array_column($chunk, 1))))
                ->get(['sheet', 'key_id', 'proven_at']);

            foreach ($rows as $row) {
                $sheet = $row->sheet ?? null;
                $keyId = $row->key_id ?? null;
                $provenAt = $row->proven_at ?? null;

                if (is_string($sheet) && is_string($keyId) && is_string($provenAt)) {
                    $proven[$sheet."\n".$keyId] = true;
                    $recorded[$sheet."\n".$keyId] = StoredTime::read($provenAt);
                }
            }
        }

        $later = [];

        foreach ($keys as $key => [$sheet, $keyId]) {
            $minute = $shown[$key] ?? null;

            if ($minute instanceof DateTimeImmutable && (! isset($recorded[$key]) || $recorded[$key] < $minute)) {
                $later[] = ['sheet' => $sheet, 'key_id' => $keyId, 'proven_at' => StoredTime::of($connection, $minute)];
            }
        }

        foreach (array_chunk($later, self::ROWS_PER_STATEMENT) as $chunk) {
            $connection->table('frontline_meter_keys')->upsert($chunk, ['sheet', 'key_id'], ['proven_at']);
        }

        return $proven;
    }

    /**
     * Whether an outcome takes a request whose key the gateway authenticated: forwarded, to a backend
     * that failed as well, answered from the cache, or refused for an ability the key lacks, and in
     * observe mode one that would have been refused for that ability or for the capacity of the
     * backend. Neither a rate limit nor a refusal for that capacity is proof: a gateway answers a
     * client that sends too many keys it does not know with the one, and a body it has no memory left
     * for with the other, in observe mode after a key that failed as well.
     */
    private function authenticated(string $outcome, string $reason): bool
    {
        return in_array($outcome, self::AUTHENTICATED, true) || ($outcome === 'would_refuse' && in_array($reason, self::AUTHENTICATED_REASONS, true));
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
