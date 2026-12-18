<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Routing;

use Pushery\FrontlineApi\Exceptions\InvalidSheetValue;
use Pushery\FrontlineApi\Support\SheetValue;

/**
 * The limit the gateway holds a route it lets through without a key to: requests per minute per
 * client address, or per value of one of the route's parameters.
 */
final readonly class GuardLimit
{
    private function __construct(public string $per, public int $perMinute) {}

    /**
     * Requests per minute from one client address.
     *
     * @throws InvalidSheetValue when the number lies outside 1 to 2^53 - 1
     */
    public static function perIp(int $perMinute): self
    {
        return new self('ip', SheetValue::between('guard limit per_minute', $perMinute, 1, SheetValue::LARGEST_INTEGER));
    }

    /**
     * Requests per minute for one value of the route parameter.
     *
     * @throws InvalidSheetValue when the parameter name is of another form or the number lies outside 1 to 2^53 - 1
     */
    public static function perParameter(string $parameter, int $perMinute): self
    {
        return new self(
            'parameter:'.SheetValue::matching('guard limit parameter', $parameter, '/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', 'a route parameter name of up to 64 characters'),
            SheetValue::between('guard limit per_minute', $perMinute, 1, SheetValue::LARGEST_INTEGER),
        );
    }

    /**
     * The limit as a declaration and the product sheet write it.
     *
     * @return array{per: string, per_minute: int}
     */
    public function toArray(): array
    {
        return ['per' => $this->per, 'per_minute' => $this->perMinute];
    }
}
