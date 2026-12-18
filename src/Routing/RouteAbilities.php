<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Routing;

use Illuminate\Container\Container;
use Pushery\FrontlineApi\Exceptions\InvalidRouteDeclaration;

/**
 * The abilities the routes on the API host ask of a key, read from the same declarations as the
 * product sheet. An application that issues keys reads them here. The route list that
 * `frontline:routes` writes is a record for review, and its path and form are no interface.
 */
final class RouteAbilities
{
    /**
     * The ability of every checked route on the API host that asks for one, each once and sorted in
     * byte order. A route declared with `anyAbility: true` asks for none, and neither does a route
     * the gateway lets through without a key. The ability of a route declared with `stealth: true`
     * counts only with `withStealth`. Without an API host the list is empty.
     *
     * @return list<string>
     *
     * @throws InvalidRouteDeclaration when the declaration of a route on the API host cannot be read
     */
    public static function required(bool $withStealth = false): array
    {
        $abilities = [];

        foreach (Container::getInstance()->make(RouteDeclarations::class)->declarations() as $declaration) {
            $entry = $declaration->entry;

            if ($entry['behavior'] === Behavior::Checked->value && $entry['ability'] !== null && ($withStealth || ! $entry['stealth'])) {
                $abilities[] = $entry['ability'];
            }
        }

        $abilities = array_unique($abilities);
        sort($abilities, SORT_STRING);

        return $abilities;
    }
}
