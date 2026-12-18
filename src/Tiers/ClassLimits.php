<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Tiers;

use Pushery\FrontlineApi\Exceptions\InvalidSheetValue;
use Pushery\FrontlineApi\Support\SheetValue;

/**
 * What a tier allows on the routes of one limit class: a counter for each key, one for each tenant
 * over all its keys, or both. A request is admitted only when every counter it falls under has
 * room left.
 */
final readonly class ClassLimits
{
    /**
     * The name of the limit class, which a route names to be counted here.
     */
    public string $class;

    /**
     * @param  string  $class  a lower-case letter followed by up to 31 characters of a-z, 0-9 and `_`
     * @param  Counter|null  $key  the counter for each key, or null to count keys not at all
     * @param  Counter|null  $tenant  the counter for each tenant, or null to count tenants not at all
     *
     * @throws InvalidSheetValue when the name is of another form or the class counts neither keys nor tenants
     */
    public function __construct(string $class, public ?Counter $key, public ?Counter $tenant = null)
    {
        $this->class = SheetValue::name('limit class', $class);

        if (! $key instanceof Counter && ! $tenant instanceof Counter) {
            throw InvalidSheetValue::because('limit class '.$this->class, 'counts neither keys nor tenants');
        }
    }

    /**
     * The limits as a product sheet writes them for the class.
     *
     * @return array{key: array{per_minute: int, per_second: int, writes_per_minute: int, concurrency: int}|null, tenant: array{per_minute: int, per_second: int, writes_per_minute: int, concurrency: int}|null}
     */
    public function toSheet(): array
    {
        return ['key' => $this->key?->toSheet(), 'tenant' => $this->tenant?->toSheet()];
    }
}
