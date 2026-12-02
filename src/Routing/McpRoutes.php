<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Routing;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Pushery\FrontlineApi\Exceptions\InvalidRouteDeclaration;

/**
 * Declares an MCP server on the API host: the POST route its clients send their messages to, and
 * the two routes `Mcp::web()` of `laravel/mcp` registers beside it on the same path, GET and DELETE,
 * which answer 405 with `Allow: POST` and which it neither names nor returns.
 *
 * The gateway knows a route only by its name and answers a method no route of a path serves like an
 * unknown path, while a client of the Model Context Protocol expects the 405. So the two routes are
 * named after the POST route, `<name>.listen` and `<name>.end`, take its ability middleware and what
 * it declares for itself, but for what follows from a route's method and transport, and all three
 * are declared with the transport of the protocol: the POST route takes JSON and answers with JSON or
 * a stream of server-sent events, GET opens that stream, and DELETE ends a session.
 *
 * @internal
 */
final class McpRoutes
{
    /**
     * The transport of the POST route, below what the route declares for itself.
     *
     * @var array<string, mixed>
     */
    private const array MESSAGES = ['media_types' => ['request' => ['application/json'], 'response' => ['application/json', 'text/event-stream']], 'stream' => true];

    /**
     * The transport of the GET route, which opens the stream of the server's messages.
     *
     * @var array<string, mixed>
     */
    private const array LISTEN = ['media_types' => ['request' => [], 'response' => ['text/event-stream']], 'stream' => true];

    /**
     * The transport of the DELETE route, which ends a session.
     *
     * @var array<string, mixed>
     */
    private const array END = ['media_types' => ['request' => [], 'response' => ['application/json']]];

    /**
     * The fields of the POST route's own declaration the other two do not take, because each of them
     * follows from a route's method and transport.
     */
    private const array OWN_TO_THE_MESSAGES = ['effect', 'max_body_bytes', 'media_types', 'cache', 'stream', 'timeout_seconds', 'operation_header', 'operations'];

    /**
     * The action key that marks a POST route as declared.
     */
    private const string DECLARED = 'frontline_mcp';

    /**
     * Declares the POST route and the two routes beside it, and returns the POST route. A path
     * without the two, such as a POST route of the application's own, declares the POST route alone.
     *
     * @param  list<string>  $abilityMiddleware  the middleware classes whose parameters are ability names
     *
     * @throws InvalidRouteDeclaration when the route has no name, serves another method than POST, or
     *                                 was declared as an MCP server before
     */
    public static function declare(Route $messages, Router $router, array $abilityMiddleware): Route
    {
        $name = $messages->getName();

        if ($name === null || $name === '') {
            throw InvalidRouteDeclaration::because('/'.ltrim($messages->uri(), '/'), 'declares an MCP server before the route has a name, which the two routes beside it are named after');
        }

        if (array_map(strtoupper(...), $messages->methods()) !== ['POST']) {
            throw InvalidRouteDeclaration::because($name, 'declares an MCP server on a route that serves '.implode(', ', $messages->methods()).', where its clients send their messages by POST alone');
        }

        if (($messages->action[self::DECLARED] ?? null) === true) {
            throw InvalidRouteDeclaration::because($name, 'declares an MCP server twice');
        }

        $layers = self::layersOf($messages, $name);
        $beside = self::besideOf($messages, $name, $router);
        $first = reset($beside);
        $group = $first === false ? 0 : self::sharedLayers($layers, self::layersOf($first, $name));
        $own = array_slice($layers, $group);

        $messages->setAction([
            ...$messages->action,
            RouteDeclaration::ACTION_KEY => [...array_slice($layers, 0, $group), self::MESSAGES, ...$own],
            self::DECLARED => true,
        ]);

        $taken = array_values(array_filter(array_map(
            static fn (array $layer): array => array_diff_key($layer, array_flip(self::OWN_TO_THE_MESSAGES)),
            $own,
        )));
        $abilities = self::abilityMiddlewareOf($messages, $router, $abilityMiddleware);

        foreach ($beside as $suffix => $route) {
            $route->setAction([
                ...$route->action,
                'as' => $name.'.'.$suffix,
                RouteDeclaration::ACTION_KEY => [...self::layersOf($route, $name), ...$taken, $suffix === 'listen' ? self::LISTEN : self::END],
            ]);

            $missing = array_values(array_diff($abilities, array_filter($route->middleware(), is_string(...))));

            if ($missing !== []) {
                $route->middleware($missing);
            }
        }

        $router->getRoutes()->refreshNameLookups();

        return $messages;
    }

    /**
     * The GET and the DELETE route on the path and host of the POST route that nobody named: no name
     * at all, or no more than the prefix of the group around them.
     *
     * @return array<'listen'|'end', Route>
     */
    private static function besideOf(Route $messages, string $name, Router $router): array
    {
        $beside = [];

        foreach ($router->getRoutes()->getRoutes() as $route) {
            if ($route === $messages || $route->getDomain() !== $messages->getDomain() || $route->uri() !== $messages->uri() || ! self::unnamed($route, $name)) {
                continue;
            }

            $methods = array_map(strtoupper(...), $route->methods());

            if ($methods === ['GET', 'HEAD']) {
                $beside['listen'] = $route;
            } elseif ($methods === ['DELETE']) {
                $beside['end'] = $route;
            }
        }

        return $beside;
    }

    /**
     * Whether a route carries no name of its own: none, or the prefix of the group around it, which
     * ends in a dot and which the name of the POST route in that group starts with.
     */
    private static function unnamed(Route $route, string $name): bool
    {
        $given = $route->getName();

        return $given === null || $given === '' || (str_ends_with($given, '.') && str_starts_with($name, $given));
    }

    /**
     * The layers of a route's declaration, the group's first.
     *
     * @return list<array<array-key, mixed>>
     */
    private static function layersOf(Route $route, string $name): array
    {
        $written = $route->getAction(RouteDeclaration::ACTION_KEY) ?? [];

        if (! is_array($written) || ! array_is_list($written)) {
            throw InvalidRouteDeclaration::because($name, 'holds no list of layers under the action key "'.RouteDeclaration::ACTION_KEY.'"');
        }

        $layers = [];

        foreach ($written as $layer) {
            if (! is_array($layer)) {
                throw InvalidRouteDeclaration::because($name, 'holds a layer that is no list of fields');
            }

            $layers[] = $layer;
        }

        return $layers;
    }

    /**
     * How many layers two routes of one group share from the start: the group's, which Laravel wrote
     * into each route when it was registered.
     *
     * @param  list<array<array-key, mixed>>  $layers
     * @param  list<array<array-key, mixed>>  $beside
     */
    private static function sharedLayers(array $layers, array $beside): int
    {
        $shared = 0;

        while ($shared < count($layers) && $shared < count($beside) && $layers[$shared] === $beside[$shared]) {
            $shared++;
        }

        return $shared;
    }

    /**
     * The middleware of the POST route, as written, that names its ability.
     *
     * @param  list<string>  $abilityMiddleware
     * @return list<string>
     */
    private static function abilityMiddlewareOf(Route $messages, Router $router, array $abilityMiddleware): array
    {
        $found = [];

        foreach (array_filter($messages->middleware(), is_string(...)) as $entry) {
            foreach ($router->resolveMiddleware([$entry]) as $resolved) {
                if (is_string($resolved) && in_array(strstr($resolved, ':', true), $abilityMiddleware, true)) {
                    $found[] = $entry;

                    break;
                }
            }
        }

        return array_values(array_unique($found));
    }
}
