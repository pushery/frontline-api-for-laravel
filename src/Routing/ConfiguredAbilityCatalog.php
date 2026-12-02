<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Routing;

use Illuminate\Contracts\Config\Repository;
use Pushery\FrontlineApi\Contracts\AbilityCatalog;

/**
 * The abilities `frontline-api.abilities` lists, the catalog the package binds unless the
 * application binds its own.
 *
 * @internal
 */
final readonly class ConfiguredAbilityCatalog implements AbilityCatalog
{
    public function __construct(private Repository $config) {}

    public function abilities(): array
    {
        $abilities = $this->config->get('frontline-api.abilities');

        return array_values(array_filter(is_array($abilities) ? $abilities : [], is_string(...)));
    }
}
