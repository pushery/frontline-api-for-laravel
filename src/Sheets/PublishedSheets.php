<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Sheets;

use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Date;
use Pushery\FrontlineApi\Support\StoredTime;

/**
 * The sheet last published under each name: its sequence, the digest of its content, the time it
 * went out, the end of its lifetime, whether it withdraws a scope, the keys a key sheet lists, and
 * when and why the sheet last could not go out anew.
 *
 * @internal
 */
final readonly class PublishedSheets
{
    /**
     * The names one statement asks for, well below the bound parameters every engine accepts.
     */
    private const int NAMES_PER_STATEMENT = 500;

    public function __construct(private DatabaseManager $database) {}

    /**
     * The sheet last published under the name, or null for none.
     *
     * @return array{name: string, sequence: int, digest: string, published_at: DateTimeImmutable, expires_at: DateTimeImmutable, withdrawn: bool, key_count: int|null, refused_at: DateTimeImmutable|null, refused_reason: string|null}|null
     */
    public function last(string $product, string $environment, string $name): ?array
    {
        return $this->sheet($this->database->connection()->table('frontline_sheets')
            ->where('product', $product)
            ->where('environment', $environment)
            ->where('name', $name)
            ->first());
    }

    /**
     * The sequence of each sheet whose lifetime has not ended, by name: the sheets the gateways
     * count, and the ones a heartbeat names. Each call reads the table and the clock again, so two
     * calls can answer differently.
     *
     * @return array<string, int>
     *
     * @phpstan-impure
     */
    public function current(string $product, string $environment): array
    {
        $now = Date::now()->getTimestamp();
        $current = [];

        foreach ($this->published($product, $environment) as $sheet) {
            if ($sheet['expires_at']->getTimestamp() > $now) {
                $current[$sheet['name']] = $sheet['sequence'];
            }
        }

        return $current;
    }

    /**
     * Every sheet last published for the product and environment, by name in byte order.
     *
     * @return list<array{name: string, sequence: int, digest: string, published_at: DateTimeImmutable, expires_at: DateTimeImmutable, withdrawn: bool, key_count: int|null, refused_at: DateTimeImmutable|null, refused_reason: string|null}>
     */
    public function published(string $product, string $environment): array
    {
        $sheets = [];

        foreach ($this->database->connection()->table('frontline_sheets')->where('product', $product)->where('environment', $environment)->get() as $row) {
            $sheet = $this->sheet($row);

            if ($sheet !== null) {
                $sheets[$sheet['name']] = $sheet;
            }
        }

        ksort($sheets, SORT_STRING);

        return array_values($sheets);
    }

    /**
     * Of the names, each one under which the package published a sheet it has not withdrawn, whether
     * the lifetime of that sheet has ended or not. A name without a record is none of them.
     *
     * @param  list<string>  $names
     * @return array<string, true>
     */
    public function notWithdrawn(string $product, string $environment, array $names): array
    {
        $kept = [];

        foreach (array_chunk($names, self::NAMES_PER_STATEMENT) as $chunk) {
            $rows = $this->database->connection()->table('frontline_sheets')
                ->where('product', $product)
                ->where('environment', $environment)
                ->whereIn('name', $chunk)
                ->get(['name', 'withdrawn']);

            foreach ($rows as $row) {
                $name = $row->name ?? null;

                // A boolean column answers true on PostgreSQL and 1 on SQLite and MySQL.
                if (is_string($name) && ! in_array($row->withdrawn ?? null, [true, 1, '1'], true)) {
                    $kept[$name] = true;
                }
            }
        }

        return $kept;
    }

    /**
     * The digest a heartbeat carries over the sheets current by name: the SHA-256 over one line
     * `<name> <sequence>` per sheet, each ended by a line feed, sorted by name in byte order. A
     * gateway computes the same over the sheets it holds.
     *
     * @param  array<string, int>  $current
     */
    public static function digest(array $current): string
    {
        ksort($current, SORT_STRING);
        $lines = '';

        foreach ($current as $name => $sequence) {
            $lines .= $name.' '.$sequence."\n";
        }

        return 'sha256:'.hash('sha256', $lines);
    }

    /**
     * @param  int|null  $keyCount  the keys a key sheet lists, or null for the product sheet
     */
    public function record(string $product, string $environment, string $name, int $sequence, string $digest, DateTimeInterface $publishedAt, DateTimeInterface $expiresAt, bool $withdrawn = false, ?int $keyCount = null): void
    {
        $connection = $this->database->connection();

        $connection->table('frontline_sheets')->upsert(
            [[
                'product' => $product,
                'environment' => $environment,
                'name' => $name,
                'sequence' => $sequence,
                'digest' => $digest,
                'published_at' => StoredTime::of($connection, $publishedAt),
                'expires_at' => StoredTime::of($connection, $expiresAt),
                'withdrawn' => $withdrawn,
                'key_count' => $keyCount,
                'refused_at' => null,
                'refused_reason' => null,
            ]],
            ['product', 'environment', 'name'],
            ['sequence', 'digest', 'published_at', 'expires_at', 'withdrawn', 'key_count', 'refused_at', 'refused_reason'],
        );
    }

    /**
     * Notes on the record of a sheet that it could not go out anew, and why. The sheet on record
     * stays in effect, and the next publication clears the note. A sheet without a record gets
     * none: it reached no gateway.
     */
    public function refuse(string $product, string $environment, string $name, string $reason, DateTimeInterface $refusedAt): void
    {
        $connection = $this->database->connection();

        $connection->table('frontline_sheets')
            ->where('product', $product)
            ->where('environment', $environment)
            ->where('name', $name)
            ->update(['refused_at' => StoredTime::of($connection, $refusedAt), 'refused_reason' => mb_substr($reason, 0, 500)]);
    }

    /**
     * Removes the record of a sheet, once the sheet itself is gone from the store.
     */
    public function forget(string $product, string $environment, string $name): void
    {
        $this->database->connection()->table('frontline_sheets')
            ->where('product', $product)
            ->where('environment', $environment)
            ->where('name', $name)
            ->delete();
    }

    /**
     * A row of the table as a sheet, or null for none.
     *
     * @return array{name: string, sequence: int, digest: string, published_at: DateTimeImmutable, expires_at: DateTimeImmutable, withdrawn: bool, key_count: int|null, refused_at: DateTimeImmutable|null, refused_reason: string|null}|null
     */
    private function sheet(?object $row): ?array
    {
        $name = $row->name ?? null;
        $sequence = $row->sequence ?? null;
        $digest = $row->digest ?? null;
        $publishedAt = $row->published_at ?? null;
        $expiresAt = $row->expires_at ?? null;
        $withdrawn = $row->withdrawn ?? null;
        $keyCount = $row->key_count ?? null;
        $refusedAt = $row->refused_at ?? null;
        $refusedReason = $row->refused_reason ?? null;

        if (! is_string($name) || ! is_numeric($sequence) || ! is_string($digest) || ! is_string($publishedAt) || ! is_string($expiresAt)) {
            return null;
        }

        return [
            'name' => $name,
            'sequence' => (int) $sequence,
            'digest' => $digest,
            'published_at' => StoredTime::read($publishedAt),
            'expires_at' => StoredTime::read($expiresAt),
            // A boolean column answers true on PostgreSQL and 1 on SQLite and MySQL.
            'withdrawn' => in_array($withdrawn, [true, 1, '1'], true),
            'key_count' => is_numeric($keyCount) ? (int) $keyCount : null,
            'refused_at' => is_string($refusedAt) ? StoredTime::read($refusedAt) : null,
            'refused_reason' => is_string($refusedReason) ? $refusedReason : null,
        ];
    }
}
