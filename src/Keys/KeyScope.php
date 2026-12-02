<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Keys;

use Pushery\FrontlineApi\Support\SheetValue;

/**
 * Which key sheet a set of keys belongs to.
 *
 * A product keeps its keys either in one sheet for the whole product or in one sheet per tenant,
 * named by the tenant part its keys carry. The gateway finds the sheet of a key by that part.
 */
final readonly class KeyScope
{
    /**
     * The form of the tenant part a scope of a tenant is named by, as the key sheet writes it.
     */
    private const string TENANT = '/\A[a-z0-9]{1,32}\z/';

    /**
     * @param  string|null  $tenant  the tenant part of the keys in this scope, or null for the product scope
     */
    private function __construct(public ?string $tenant) {}

    /**
     * The one scope that holds every key of the product.
     */
    public static function product(): self
    {
        return new self(null);
    }

    /**
     * The scope of one tenant, by the tenant part its keys carry.
     */
    public static function tenant(string $tenant): self
    {
        return new self(SheetValue::matching('scope tenant', $tenant, self::TENANT, '1 to 32 characters of a-z and 0-9'));
    }

    /**
     * The scope as a key sheet writes it.
     *
     * @return array{scope: 'product'|'tenant', tenant: string|null}
     */
    public function toSheet(): array
    {
        return ['scope' => $this->tenant === null ? 'product' : 'tenant', 'tenant' => $this->tenant];
    }
}
