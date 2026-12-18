<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Http;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Pushery\FrontlineApi\Routing\RouteChecks;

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

    /**
     * Whether the gateway signed a request, checked before the router has matched it to a route:
     * against the longest timeout a route can declare, from the values as they reached the
     * application. With the check switched off, every request counts as signed. The check on the
     * route holds the route's own timeout and its name.
     */
    public static function signedBeforeRouting(Request $request, Repository $config, Application $app): bool
    {
        if (! self::required($config, $app)) {
            return true;
        }

        return GatewaySignature::verify(
            array_values(array_filter($request->headers->all(GatewaySignature::HEADER), is_string(...))),
            SignedRequest::of($request),
            self::accepted($config),
            Date::now()->getTimestamp(),
            RouteChecks::LONGEST_TIMEOUT_SECONDS,
        ) === SignatureVerdict::Valid;
    }
}
