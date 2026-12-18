<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Keys;

use Pushery\FrontlineApi\Exceptions\InvalidSheetValue;
use Pushery\FrontlineApi\Support\SheetValue;

/**
 * Which key sheet a set of keys belongs to.
 *
 * A gateway looks a key up only in the sheet of the key's tenant part: a key without a tenant part
 * in the sheet of the product scope, and a key with one in the sheet of the tenant scope of that
 * part. A product whose keys are of both kinds keeps both kinds of sheet.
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
     * The scope of the keys without a tenant part. A key with one belongs in the tenant scope of
     * that part, since a gateway does not look for it here.
     */
    public static function product(): self
    {
        return new self(null);
    }

    /**
     * The scope of one tenant, by the tenant part its keys carry.
     *
     * @throws InvalidSheetValue when the tenant part is not 1 to 32 characters of a-z and 0-9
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

    /**
     * The name of the scope's key sheet: `keys` for the product, `keys:<tenant>` for a tenant. The
     * gateways report a count of the meter under the same name.
     */
    public function sheetName(): string
    {
        return $this->tenant === null ? 'keys' : 'keys:'.$this->tenant;
    }
}
