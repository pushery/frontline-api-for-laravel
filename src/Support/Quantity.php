<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Support;

/**
 * A number with the noun it counts, as the messages of the package write it: the noun in the
 * singular for one, and in the plural for every other number, zero included.
 *
 * @internal
 */
final class Quantity
{
    public static function of(int $number, string $one, string $many): string
    {
        return $number.' '.($number === 1 ? $one : $many);
    }
}
