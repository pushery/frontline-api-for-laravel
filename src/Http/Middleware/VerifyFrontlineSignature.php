<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Date;
use Pushery\FrontlineApi\Exceptions\InvalidRouteDeclaration;
use Pushery\FrontlineApi\Http\CachePermission;
use Pushery\FrontlineApi\Http\GatewayCheck;
use Pushery\FrontlineApi\Http\GatewayRequest;
use Pushery\FrontlineApi\Http\GatewaySignature;
use Pushery\FrontlineApi\Http\SignatureVerdict;
use Pushery\FrontlineApi\Http\SignedRequest;
use Pushery\FrontlineApi\Routing\RouteDeclarations;

/**
 * Lets a request to a route on the API host through only when the gateway signed it, within the
 * window the route's timeout allows, and answers every other request with the 404 of an unknown
 * path, so a request that bypasses the gateway learns nothing about the route.
 *
 * The signed text is built from what reached the application: the method of the request line,
 * never an overridden one; the raw Host header; the request target as REQUEST_URI holds it; and
 * the other headers as they were sent. After a valid signature, GatewayRequest::of() reads the
 * request id, the key, the tenant and the route the gateway sent.
 *
 * The signature holds for the route the gateway checked, named in `Frontline-Route`, and a request
 * that Laravel matched to another route gets the same 404. In observe mode, `frontline-api.gateway.mode`,
 * the gateway forwards a request that matches no route of its product sheet without that header. Such
 * a request reaches the route Laravel matches, within the longest timeout of the routes on the API
 * host; in enforce mode it gets the 404.
 *
 * The package puts it first in Laravel's middleware priority, so it runs before every middleware
 * that list orders, authentication and the binding of a model among them, and neither ever answers
 * first. A middleware outside that list runs where the route names it, so name this one first.
 *
 * `frontline-api.gateway.require_signature` switches the check off only in the environments `local`
 * and `testing`, where an application runs without a gateway. In every other environment the check
 * stays on, whatever the setting says.
 */
final readonly class VerifyFrontlineSignature
{
    /**
     * The timeout the check gives the gateway's health probe, in seconds. The gateway waits 2
     * seconds for the probe's answer, so a probe it still waits for is always inside it.
     */
    public const int HEALTH_TIMEOUT_SECONDS = 5;

    public function __construct(private Repository $config, private RouteDeclarations $declarations, private Application $app) {}

    /**
     * @param  Closure(Request): mixed  $next
     * @return mixed the response of the rest of the stack, of whatever class the route answers with
     */
    public function handle(Request $request, Closure $next): mixed
    {
        if (! GatewayCheck::required($this->config, $this->app)) {
            return $this->permittedCache($request, $next($request));
        }

        $signed = SignedRequest::of($request);
        $unrouted = $signed->route === '' && $this->config->get('frontline-api.gateway.mode') === 'observe';
        $timeout = $unrouted ? $this->declarations->longestTimeout() : $this->timeout($request);

        $verdict = $timeout === null ? null : GatewaySignature::verify(
            array_values(array_filter($request->headers->all('frontline-signature'), is_string(...))),
            $signed,
            GatewayCheck::accepted($this->config),
            Date::now()->getTimestamp(),
            $timeout,
        );

        $route = $request->route();

        // A valid signature holds only for the route the gateway checked: a request Laravel matched
        // to another route, by another reading of its path, gets the same answer as no signature.
        // Without a route name it reaches the route Laravel matches, in observe mode only. A route
        // whose declaration cannot be read has no window to check a signature in, and no product
        // sheet can be built with it, so it gets the same answer.
        if ($verdict !== SignatureVerdict::Valid || ! $route instanceof Route || (! $unrouted && $route->getName() !== $signed->route)) {
            // The exception and the message the router throws for a path no route matches.
            abort(404, sprintf('The route %s could not be found.', $request->path()));
        }

        $request->attributes->set(GatewayRequest::class, new GatewayRequest($signed->requestId, $signed->keyId, $signed->tenant, $signed->route));

        return $this->permittedCache($request, $next($request));
    }

    /**
     * The response without a `Frontline-Cache` header the gateway must not act on. The header stays
     * only on a `GET` or `HEAD` request to a route whose declaration allows caching and that is no
     * stream, on a response with status 200, and only as a permission the gateway reads.
     *
     * Laravel hands a route middleware the response as a Symfony response, of whatever class the
     * route answered with, so the header is reached through the response's own `headers`.
     *
     * @param  mixed  $response  the response of the rest of the stack, of whatever class the route answers with
     * @return mixed the same response, without the header where the gateway must not act on it
     */
    private function permittedCache(Request $request, mixed $response): mixed
    {
        $headers = is_object($response) && property_exists($response, 'headers') ? $response->headers : null;

        if (is_object($response) && is_object($headers) && method_exists($headers, 'get') && method_exists($headers, 'remove') && ! $this->cachePermitted($request, $response, $headers->get(CachePermission::HEADER))) {
            $headers->remove(CachePermission::HEADER);
        }

        return $response;
    }

    /**
     * Whether the gateway may act on the response's `Frontline-Cache` value, or there is none.
     *
     * @param  mixed  $value  the header's value as the response's header bag answers it
     */
    private function cachePermitted(Request $request, object $response, mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        $route = $request->route();

        try {
            $entry = $route instanceof Route && $route->getName() !== RouteDeclarations::HEALTH_ROUTE ? $this->declarations->declarationOf($route)->entry : null;
        } catch (InvalidRouteDeclaration) {
            return false;
        }

        return $entry !== null
            && $entry['cache']
            && ! $entry['stream']
            && in_array($request->getRealMethod(), ['GET', 'HEAD'], true)
            && method_exists($response, 'getStatusCode')
            && $response->getStatusCode() === 200
            && is_string($value)
            && CachePermission::fromHeader($value) instanceof CachePermission;
    }

    /**
     * The timeout of the matched route: fixed for the health probe, declared for every other route,
     * and none for a route whose declaration cannot be read.
     */
    private function timeout(Request $request): ?int
    {
        $route = $request->route();

        if (! $route instanceof Route || $route->getName() === RouteDeclarations::HEALTH_ROUTE) {
            return self::HEALTH_TIMEOUT_SECONDS;
        }

        try {
            return $this->declarations->declarationOf($route)->entry['timeout_seconds'];
        } catch (InvalidRouteDeclaration) {
            return null;
        }
    }
}
