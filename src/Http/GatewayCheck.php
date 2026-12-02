<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Http;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;

/**
 * The settings of the check of the gateway's signature: whether it runs, and the secrets it checks a
 * signature against.
 *
 * @internal
 */
final class GatewayCheck
{
    /**
     * Whether the check runs: always, unless `frontline-api.gateway.require_signature` switches it off
     * in the environment `local` or `testing`.
     */
    public static function required(Repository $config, Application $app): bool
    {
        return $config->get('frontline-api.gateway.require_signature') !== false
            || $app->environment('local', 'testing') !== true;
    }

    /**
     * The current secret and, during a change, the previous one, each only where it is usable.
     *
     * @return list<string>
     */
    public static function accepted(Repository $config): array
    {
        $accepted = [];

        foreach (['frontline-api.gateway.secret', 'frontline-api.gateway.previous_secret'] as $key) {
            $secret = $config->get($key);

            if (is_string($secret) && GatewaySignature::isUsableMaterial($secret)) {
                $accepted[] = $secret;
            }
        }

        return $accepted;
    }
}
