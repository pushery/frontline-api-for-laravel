<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Answers a request on the API host whose method no route of its path serves with the 404 of an
 * unknown path, before the router answers it with the methods the path serves.
 *
 * A route is a method and a path, and the gateway answers a request with another method like an
 * unknown path. The router would answer it with a 405 that lists the methods of the path, and an
 * `OPTIONS` with a 200 that lists them in `Allow`, so a request that reached the entrance without
 * the gateway would learn the routes of the API host. No route on the API host serves `OPTIONS`, so
 * every `OPTIONS` there gets the 404, the preflight of a browser included. A path no route matches
 * goes on to the router, which answers it as before, and on every other host nothing changes.
 *
 * The package runs it right after the refusal of a method override.
 */
final readonly class RefuseUnservedMethod
{
    public function __construct(
        private Repository $config,
        private Router $router,
    ) {}

    /**
     * @param  Closure(Request): mixed  $next
     * @return mixed the response of the rest of the stack, of whatever class the application answers with
     */
    public function handle(Request $request, Closure $next): mixed
    {
        $host = $this->config->get('frontline-api.host');

        if (is_string($host) && $host !== '' && $request->getHost() === $host && $this->unserved($request)) {
            // The exception and the message the router throws for a path no route matches.
            abort(404, sprintf('The route %s could not be found.', $request->path()));
        }

        return $next($request);
    }

    /**
     * Whether the request is an `OPTIONS`, or the routes of its path serve other methods than its own.
     */
    private function unserved(Request $request): bool
    {
        if ($request->isMethod('OPTIONS')) {
            return true;
        }

        try {
            $this->router->getRoutes()->match($request);
        } catch (MethodNotAllowedHttpException) {
            return true;
        } catch (NotFoundHttpException) {
            return false;
        }

        return false;
    }
}
