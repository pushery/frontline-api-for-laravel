<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Status;

use DateTimeImmutable;
use Illuminate\Database\Connection;
use Pushery\FrontlineApi\Meter\MeterStream;
use Pushery\FrontlineApi\Support\StoredTime;

/**
 * How far the meter stream of a product and environment has been read: the position and the time of
 * the last round, the oldest entry the stream holds past the position, what was discarded, and per
 * start of a gateway the batches read and lost.
 *
 * @internal
 */
final readonly class MeterState
{
    /**
     * @param  list<array{gateway: string, boot: string, batch: int, lost: int, lost_at: DateTimeImmutable|null, read_at: DateTimeImmutable}>  $boots
     */
    public function __construct(
        public ?string $position,
        public ?DateTimeImmutable $readAt,
        public ?string $oldestUnread,
        public int $discarded,
        public ?DateTimeImmutable $discardedAt,
        public ?string $discardedReason,
        public array $boots,
    ) {}

    /**
     * What the database records about the reading of the stream. The oldest entry past the position
     * is the store's to answer; see withOldestUnread().
     */
    public static function read(Connection $connection, string $product, string $environment): self
    {
        $read = $connection->table('frontline_meter_reads')->where('product', $product)->where('environment', $environment)->first();
        $boots = [];

        foreach ($connection->table('frontline_meter_boots')->where('product', $product)->where('environment', $environment)->orderBy('gateway')->orderBy('read_at')->get() as $row) {
            $gateway = $row->gateway ?? null;
            $boot = $row->boot ?? null;
            $batch = $row->batch ?? null;
            $lost = $row->lost ?? null;
            $readAt = self::time($row->read_at ?? null);

            if (is_string($gateway) && is_string($boot) && is_numeric($batch) && is_numeric($lost) && $readAt instanceof DateTimeImmutable) {
                $boots[] = ['gateway' => $gateway, 'boot' => $boot, 'batch' => (int) $batch, 'lost' => (int) $lost, 'lost_at' => self::time($row->lost_at ?? null), 'read_at' => $readAt];
            }
        }

        $position = $read->position ?? null;
        $discarded = $read->discarded ?? null;
        $reason = $read->discarded_reason ?? null;

        return new self(
            is_string($position) && MeterStream::isPosition($position) ? $position : null,
            self::time($read->read_at ?? null),
            null,
            is_numeric($discarded) ? (int) $discarded : 0,
            self::time($read->discarded_at ?? null),
            is_string($reason) ? $reason : null,
            $boots,
        );
    }

    /**
     * The same reading with the id of the oldest entry the stream holds past the position, or null
     * while nothing waits there.
     */
    public function withOldestUnread(?string $id): self
    {
        return new self($this->position, $this->readAt, $id, $this->discarded, $this->discardedAt, $this->discardedReason, $this->boots);
    }

    /**
     * How many seconds ago the oldest entry not yet counted was added, by the milliseconds of its id;
     * zero while nothing waits.
     */
    public function behindSeconds(DateTimeImmutable $now): int
    {
        if ($this->oldestUnread === null) {
            return 0;
        }

        return max(0, $now->getTimestamp() - intdiv((int) strstr($this->oldestUnread, '-', true), 1000));
    }

    /**
     * The time the newest batch of any start of a gateway was read, or null before the first.
     */
    public function lastBatchAt(): ?DateTimeImmutable
    {
        $last = null;

        foreach ($this->boots as $boot) {
            $last = $last === null || $boot['read_at'] > $last ? $boot['read_at'] : $last;
        }

        return $last;
    }

    /**
     * @param  mixed  $stored  a column of a row the database answered, which the driver types
     */
    private static function time(mixed $stored): ?DateTimeImmutable
    {
        return is_string($stored) ? StoredTime::read($stored) : null;
    }
}
