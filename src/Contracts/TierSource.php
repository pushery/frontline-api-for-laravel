<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Contracts;

use Pushery\FrontlineApi\Tiers\Tier;

/**
 * Where the application's tiers come from.
 *
 * A tier says, per limit class, how many requests a key, a tenant or both may make. The product
 * sheet carries the tiers to the gateway, and the application's own rate limits can read the same
 * numbers from here, so the two never disagree.
 *
 * Register the implementing class in `frontline-api.sources.tiers`, or bind this interface in a
 * service provider.
 */
interface TierSource
{
    /**
     * Every tier the application's keys and tenants can be on. Every tier names the same limit
     * classes, since a route is counted in one class whatever tier its caller is on.
     *
     * @return iterable<Tier>
     */
    public function tiers(): iterable;
}
