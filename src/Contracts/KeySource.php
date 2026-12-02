<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Contracts;

use Pushery\FrontlineApi\Keys\Key;
use Pushery\FrontlineApi\Keys\KeyScope;

/**
 * Where the application's keys come from.
 *
 * The package keeps no key of its own. It asks this source which scopes the keys are kept in and
 * which keys each scope holds, and writes them into the key sheets the gateway reads. Both methods
 * may return a generator or a lazy collection, so a scope with many keys is written one key at a
 * time instead of being loaded whole.
 *
 * Register the implementing class in `frontline-api.sources.keys`, or bind this interface in a
 * service provider.
 */
interface KeySource
{
    /**
     * The scopes the application keeps its keys in: the product scope alone, or one tenant scope
     * per tenant part its keys carry.
     *
     * @return iterable<KeyScope>
     */
    public function scopes(): iterable;

    /**
     * Every key of the scope that is issued and not revoked. A revoked key must not be returned:
     * its absence from the sheet is what makes the gateway refuse it.
     *
     * @return iterable<Key>
     */
    public function keys(KeyScope $scope): iterable;
}
