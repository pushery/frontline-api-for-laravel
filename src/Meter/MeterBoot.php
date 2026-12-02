<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Meter;

use DateTimeImmutable;

/**
 * The batches read since one start of a gateway: the highest number read, the batches missing below
 * it, and when a gap was last found.
 *
 * A gateway numbers its batches from 1 without gaps at each start and adds them to the stream in
 * that order, so a number at or below the highest one read belongs to a batch whose counts were
 * taken, and a number past the next one leaves out batches the stream lost.
 *
 * @internal
 */
final class MeterBoot
{
    /**
     * Whether a batch of this start was taken since it was loaded.
     */
    public bool $taken = false;

    public function __construct(
        public readonly string $gateway,
        public readonly string $boot,
        public readonly bool $recorded,
        public int $batch = 0,
        public int $lost = 0,
        public ?DateTimeImmutable $lostAt = null,
    ) {}

    /**
     * Takes the number of a batch: true when its counts are new, false for a batch read before.
     */
    public function take(int $batch, DateTimeImmutable $now): bool
    {
        if ($batch <= $this->batch) {
            return false;
        }

        if ($batch > $this->batch + 1) {
            $this->lost += $batch - $this->batch - 1;
            $this->lostAt = $now;
        }

        $this->batch = $batch;
        $this->taken = true;

        return true;
    }
}
