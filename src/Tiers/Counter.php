<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Tiers;

use Pushery\FrontlineApi\Exceptions\InvalidSheetValue;
use Pushery\FrontlineApi\Support\SheetValue;

/**
 * The numbers one counter of a limit class allows: per key, or per tenant over all its keys.
 */
final readonly class Counter
{
    /**
     * Requests per calendar minute.
     */
    public int $perMinute;

    /**
     * Requests per calendar second.
     */
    public int $perSecond;

    /**
     * Requests per minute to routes that write or delete; 0 refuses them.
     */
    public int $writesPerMinute;

    /**
     * Requests at the same time.
     */
    public int $concurrency;

    /**
     * @throws InvalidSheetValue when a number lies outside 1 to 2^53 - 1, or 0 to 2^53 - 1 for the writes per minute
     */
    public function __construct(int $perMinute, int $perSecond, int $writesPerMinute, int $concurrency)
    {
        $this->perMinute = SheetValue::between('counter per_minute', $perMinute, 1, SheetValue::LARGEST_INTEGER);
        $this->perSecond = SheetValue::between('counter per_second', $perSecond, 1, SheetValue::LARGEST_INTEGER);
        $this->writesPerMinute = SheetValue::between('counter writes_per_minute', $writesPerMinute, 0, SheetValue::LARGEST_INTEGER);
        $this->concurrency = SheetValue::between('counter concurrency', $concurrency, 1, SheetValue::LARGEST_INTEGER);
    }

    /**
     * The counter as a product sheet writes it.
     *
     * @return array{per_minute: int, per_second: int, writes_per_minute: int, concurrency: int}
     */
    public function toSheet(): array
    {
        return [
            'per_minute' => $this->perMinute,
            'per_second' => $this->perSecond,
            'writes_per_minute' => $this->writesPerMinute,
            'concurrency' => $this->concurrency,
        ];
    }
}
