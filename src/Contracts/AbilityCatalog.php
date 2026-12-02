<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Contracts;

/**
 * The abilities the application's keys can carry. The check of the route declarations holds the
 * ability of every route on the API host against this list, so a misspelled ability fails in the
 * application's own suite instead of locking every key out of the route.
 *
 * The package binds an implementation that reads `frontline-api.abilities`. An application whose
 * catalog lives elsewhere binds its own.
 */
interface AbilityCatalog
{
    /**
     * @return list<string>
     */
    public function abilities(): array;
}
