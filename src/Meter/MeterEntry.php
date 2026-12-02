<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Meter;

use DateTimeImmutable;

/**
 * The requests of one minute a gateway counted with the same key sheet, key, route, operation,
 * outcome, status class, duration bucket and reason. A value the gateway reports as missing is an
 * empty string, as the counts table stores it.
 *
 * @internal
 */
final readonly class MeterEntry
{
    public function __construct(
        public DateTimeImmutable $minute,
        public string $sheet,
        public string $keyId,
        public string $route,
        public string $operation,
        public string $outcome,
        public string $statusClass,
        public string $duration,
        public string $reason,
        public int $count,
    ) {}

    /**
     * What identifies the entry's row in the counts table, the minute as its Unix time.
     */
    public function identity(): string
    {
        return implode("\n", [$this->minute->getTimestamp(), $this->sheet, $this->keyId, $this->route, $this->operation, $this->outcome, $this->statusClass, $this->duration, $this->reason]);
    }
}
