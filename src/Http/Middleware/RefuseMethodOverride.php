<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use UnexpectedValueException;

/**
 * Answers a request on the API host whose method Laravel would override with the 404 of an unknown
 * path, before any route is matched.
 *
 * Laravel takes the method of a POST from `X-HTTP-Method-Override` or from a `_method` in the query
 * or the body, a JSON:API document included, and matches its routes by that method. The gateway
 * checked the method of the request line, and it reads no body, so on the API host a request may
 * only ever reach the route of the method it was sent with. On every other host the override keeps
 * working, for the forms of the application.
 *
 * The package runs it in the global middleware right after TrustGateway, so it sees the public name
 * of the request, and before any route is matched.
 */
final readonly class RefuseMethodOverride
{
    public function __construct(private Repository $config) {}

    /**
     * @param  Closure(Request): mixed  $next
     * @return mixed the response of the rest of the stack, of whatever class the application answers with
     */
    public function handle(Request $request, Closure $next): mixed
    {
        $host = $this->config->get('frontline-api.host');

        if (is_string($host) && $host !== '' && $request->getHost() === $host && $this->overridden($request)) {
            // The exception and the message the router throws for a path no route matches.
            abort(404, sprintf('The route %s could not be found.', $request->path()));
        }

        return $next($request);
    }

    /**
     * Whether the method Laravel matches by differs from the method of the request line. An override
     * Symfony refuses as malformed counts as one, since the request asked for it.
     */
    private function overridden(Request $request): bool
    {
        try {
            return $request->getMethod() !== $request->getRealMethod();
        } catch (UnexpectedValueException) {
            return true;
        }
    }
}
