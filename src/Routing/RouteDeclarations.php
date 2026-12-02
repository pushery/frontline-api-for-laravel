<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Routing;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Pushery\FrontlineApi\Contracts\AbilityCatalog;
use Pushery\FrontlineApi\Contracts\TierSource;
use Pushery\FrontlineApi\Exceptions\InvalidRouteDeclaration;
use Pushery\FrontlineApi\Exceptions\SourceNotRegistered;
use Pushery\FrontlineApi\Http\Middleware\VerifyFrontlineSignature;
use Pushery\FrontlineApi\Support\SheetValue;

/**
 * Every route on the API host, each with its resolved declaration, in the order Laravel matches them,
 * which is the order of the routes in the product sheet: the gateway takes the first that matches.
 *
 * The API host is `frontline-api.host`. A route without a domain answers on every host, and the
 * gateway refuses it on the API host as an unknown route, so it is neither read nor listed. The
 * gateway's own health probe is left out as well.
 *
 * @internal
 */
final readonly class RouteDeclarations
{
    /**
     * The name of the route the gateway's health probe calls.
     */
    public const string HEALTH_ROUTE = 'frontline.health';

    /**
     * The settings that write a whole number into the product sheet, each with the least and the
     * most the gateway takes there: the backend's concurrency and timeout, the timeout of the
     * backend being the default timeout of a route, and the defaults of a route's body limit and
     * timeouts.
     */
    private const array SHEET_SETTINGS = [
        'frontline-api.backend.max_concurrency' => [1, 100000],
        'frontline-api.declaration.max_body_bytes' => [0, SheetValue::LARGEST_INTEGER],
        'frontline-api.declaration.timeout_seconds' => [1, RouteChecks::LONGEST_TIMEOUT_SECONDS],
        'frontline-api.declaration.stream_timeout_seconds' => [1, RouteChecks::LONGEST_TIMEOUT_SECONDS],
    ];

    public function __construct(private Router $router, private Repository $config) {}

    /**
     * The routes on the API host, the health probe left out.
     *
     * @return list<Route>
     */
    public function routes(): array
    {
        return array_values(array_filter($this->onTheApiHost(), static fn (Route $route): bool => $route->getName() !== self::HEALTH_ROUTE));
    }

    /**
     * Whether the route is the gateway's health probe: the route of that name on the API host, under
     * whichever path `frontline-api.gateway.health_path` gives it. The gateway calls it itself, and no
     * product sheet carries it.
     */
    public function isHealthProbe(Route $route): bool
    {
        return $route->getName() === self::HEALTH_ROUTE && in_array($route, $this->onTheApiHost(), true);
    }

    /**
     * Every route on the API host, in the order Laravel matches them.
     *
     * @return array<Route>
     */
    private function onTheApiHost(): array
    {
        $host = $this->config->get('frontline-api.host');

        if (! is_string($host) || $host === '') {
            return [];
        }

        return array_filter($this->router->getRoutes()->getRoutes(), static fn (Route $route): bool => $route->getDomain() === $host);
    }

    /**
     * The declaration of every route on the API host.
     *
     * @return list<RouteDeclaration>
     */
    public function declarations(): array
    {
        $entries = $this->config->get('frontline-api.routes');
        $entries = is_array($entries) ? $entries : [];
        $defaults = $this->defaults();
        $abilityMiddleware = $this->abilityMiddleware();

        return array_map(fn (Route $route): RouteDeclaration => RouteDeclaration::resolve(
            $route,
            array_values(array_filter($this->middlewareOf($route), is_string(...))),
            $this->configEntry($entries, $route),
            $defaults,
            $abilityMiddleware,
        ), $this->routes());
    }

    /**
     * One line per problem of the routes on the API host, or an empty list: no API host, or no
     * route on it, a setting that would write a number into the product sheet the gateway does not
     * take, a declaration that cannot be read, a config entry that names no route, what the gateway
     * refuses in a route or in the routes of a product sheet as a whole, a constraint that takes a
     * `/`, a checked route that asks for no ability or for one the ability catalog does not name, a
     * limit class the tiers do not name, a route that does not run the check of the gateway's
     * signature before its other middleware, and tiers that cannot be read or that the gateway
     * would refuse.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $host = $this->config->get('frontline-api.host');

        if (! is_string($host) || $host === '') {
            return ['frontline-api.host (FRONTLINE_API_HOST) names no API host, so no route on it can be checked.'];
        }

        $routes = $this->routes();
        $problems = [...$this->settingRefusals(), ...($routes === [] ? ['No route is declared on the API host '.$host.'.'] : [])];
        $declarations = [];
        $entrances = [];

        foreach ($routes as $route) {
            try {
                $declaration = $this->declarationOf($route);
            } catch (InvalidRouteDeclaration $exception) {
                $problems[] = $exception->getMessage();

                continue;
            }

            $declarations[] = $declaration;
            $entrances = [...$entrances, ...$this->entranceProblems($declaration, $route)];
        }

        $entries = $this->config->get('frontline-api.routes');
        $names = array_map(static fn (Route $route): ?string => $route->getName(), $routes);

        foreach (array_keys(is_array($entries) ? $entries : []) as $name) {
            if (! in_array($name, $names, true)) {
                $problems[] = 'frontline-api.routes holds an entry for "'.$name.'", which names no route on the API host.';
            }
        }

        [$classes, $tierProblems] = $this->limitClasses();
        $abilities = Container::getInstance()->make(AbilityCatalog::class)->abilities();

        foreach ($declarations as $declaration) {
            $problems = [...$problems, ...RouteChecks::refusals($declaration), ...RouteChecks::unreachable($declaration), ...$this->keyProblems($declaration, $abilities, $classes)];
        }

        return [...$problems, ...$entrances, ...$tierProblems, ...self::conflicts($declarations)];
    }

    /**
     * One line per setting that would write a whole number into the product sheet outside the
     * bounds the gateway takes, which refuses the sheet as a whole. The shipped config keeps the
     * default for such a value from the environment; a published config, or a value the
     * application sets at runtime, reaches the sheet as it is. A value that is no whole number
     * is read as the shipped default and named nowhere.
     *
     * @return list<string>
     */
    public function settingRefusals(): array
    {
        $refusals = [];

        foreach (self::SHEET_SETTINGS as $key => [$least, $most]) {
            $value = $this->config->get($key);

            if (is_int($value) && ($value < $least || $value > $most)) {
                $refusals[] = $key.' holds '.$value.', where the gateway takes '.$least.' to '.$most.' and refuses a product sheet with any other number.';
            }
        }

        return $refusals;
    }

    /**
     * Whether the route runs the check of the gateway's signature before its other middleware, in
     * the order Laravel runs them: one line for a route without the check, and one for a route that
     * runs another middleware first. Laravel puts the check ahead of every middleware of its
     * priority list and leaves any other one where the route names it, so such a middleware can
     * answer a request the gateway did not sign.
     *
     * @return list<string>
     */
    private function entranceProblems(RouteDeclaration $declaration, Route $route): array
    {
        $middleware = array_values($this->middlewareOf($route));
        $first = $middleware[0] ?? null;

        if (is_string($first) && $this->isTheCheck($first)) {
            return [];
        }

        if (array_filter($middleware, $this->isTheCheckEntry(...)) === []) {
            return [RouteChecks::line($declaration, 'runs without VerifyFrontlineSignature, so a request that bypasses the gateway reaches it. Put the check first on the route or on its group')];
        }

        $before = is_string($first) ? explode(':', $first, 2)[0] : 'a middleware written as a closure';

        return [RouteChecks::line($declaration, 'runs '.$before.' before VerifyFrontlineSignature, where it can answer a request the gateway did not sign. Name the check first on the route or on its group')];
    }

    /**
     * Whether a middleware as the router resolves it is the check of the gateway's signature.
     */
    private function isTheCheck(string $middleware): bool
    {
        return $middleware === VerifyFrontlineSignature::class || str_starts_with($middleware, VerifyFrontlineSignature::class.':');
    }

    /**
     * Whether an entry of a route's middleware is the check of the gateway's signature.
     *
     * @param  mixed  $entry  what the router's list holds, which Laravel declares only as an
     *                        array: a name, or a closure for a middleware written as one
     */
    private function isTheCheckEntry(mixed $entry): bool
    {
        return is_string($entry) && $this->isTheCheck($entry);
    }

    /**
     * What the gateway refuses in the routes of a product sheet as a whole, one line each: a name
     * given to two routes, a name in the `frontline.` space the gateway keeps for its own requests,
     * and two routes that serve one method with one pattern, whatever their constraints. Laravel
     * keeps one route per method and pattern, so the second replaces the first for the methods they
     * share, while the gateway would take the first.
     *
     * @param  list<RouteDeclaration>  $declarations
     * @return list<string>
     */
    public static function conflicts(array $declarations): array
    {
        $conflicts = [];
        $seen = [];

        foreach ($declarations as $index => $declaration) {
            $entry = $declaration->entry;

            if (isset($seen[$entry['name']])) {
                $conflicts[] = 'Two routes are named "'.$entry['name'].'", and the gateway takes one route per name.';
            }

            $seen[$entry['name']] = true;

            if (str_starts_with($entry['name'], 'frontline.')) {
                $conflicts[] = 'The route "'.$entry['name'].'" takes a name the gateway keeps for its own requests, which start with "frontline.".';
            }

            foreach (array_slice($declarations, 0, $index) as $earlier) {
                $shared = array_values(array_intersect($earlier->entry['methods'], $entry['methods']));

                if ($shared !== [] && $earlier->entry['pattern'] === $entry['pattern']) {
                    $conflicts[] = 'The routes "'.$earlier->entry['name'].'" and "'.$entry['name'].'" both serve '.implode(', ', $shared).' '.$entry['pattern'].'. Laravel keeps one route per method and pattern, whatever the constraints, and the gateway takes no product sheet with two.';
                }
            }
        }

        return $conflicts;
    }

    /**
     * What a checked route asks of a key: one ability the catalog names, unless any valid key may call
     * it, and a limit class every tier names, for the route and for each of its operations.
     *
     * @param  list<string>  $abilities
     * @param  list<string>|null  $classes  null while the tiers cannot be read
     * @return list<string>
     */
    private function keyProblems(RouteDeclaration $declaration, array $abilities, ?array $classes): array
    {
        $entry = $declaration->entry;

        if ($entry['behavior'] !== 'checked') {
            return [];
        }

        $problems = [];

        if ($entry['ability'] === null && ! $declaration->anyAbility) {
            $problems[] = RouteChecks::line($declaration, 'asks a key for no ability. Name one in its ability middleware, or declare anyAbility: true for a route every valid key may call');
        }

        if ($entry['ability'] !== null && ! in_array($entry['ability'], $abilities, true)) {
            $problems[] = RouteChecks::line($declaration, 'asks for the ability "'.$entry['ability'].'", which the ability catalog does not name');
        }

        if ($entry['limit_class'] === null) {
            $problems[] = RouteChecks::line($declaration, 'has no limit class. Declare one, or set frontline-api.declaration.limit_class');
        } elseif ($classes !== null && ! in_array($entry['limit_class'], $classes, true)) {
            $problems[] = RouteChecks::line($declaration, 'counts under the limit class "'.$entry['limit_class'].'", which the tiers do not name');
        }

        foreach ($entry['operations'] ?? [] as $operation) {
            if ($classes !== null && ! in_array($operation['limit_class'], $classes, true)) {
                $problems[] = RouteChecks::line($declaration, 'counts the operation "'.$operation['name'].'" under the limit class "'.$operation['limit_class'].'", which the tiers do not name');
            }
        }

        return $problems;
    }

    /**
     * The limit classes every tier names, or null while the tiers cannot be read, and a line for
     * each reason the gateway would refuse the tiers.
     *
     * @return array{list<string>|null, list<string>}
     */
    private function limitClasses(): array
    {
        try {
            // A source may hand its tiers over lazily, as a generator or a collection, so they are
            // read into a list once, before an empty source is told apart.
            $tiers = iterator_to_array(Container::getInstance()->make(TierSource::class)->tiers(), false);
        } catch (SourceNotRegistered $exception) {
            return [null, ['The limit classes cannot be checked: '.$exception->getMessage()]];
        }

        if ($tiers === []) {
            return [null, ['The tier source names no tier, and the gateway takes no product sheet without one.']];
        }

        $sets = [];

        foreach ($tiers as $tier) {
            $set = [];

            foreach ($tier->limits as $limits) {
                $set[] = $limits->class;
            }

            sort($set);
            $sets[] = $set;
        }

        $classes = array_values(array_intersect(...$sets));

        return [$classes, count(array_unique(array_map(static fn (array $set): string => implode(',', $set), $sets))) > 1
            ? ['The tiers do not all name the same limit classes, and the gateway takes no product sheet unless they do.']
            : []];
    }

    /**
     * The longest timeout of the routes on the API host: the window the gateway gives a request that
     * matches no route of its product sheet. A route whose declaration cannot be read is no route of
     * the sheet, and the default timeout stands in while no route resolves.
     */
    public function longestTimeout(): int
    {
        $longest = 0;

        foreach ($this->routes() as $route) {
            try {
                $longest = max($longest, $this->declarationOf($route)->entry['timeout_seconds']);
            } catch (InvalidRouteDeclaration) {
                continue;
            }
        }

        return $longest > 0 ? $longest : $this->defaults()['timeout_seconds'];
    }

    /**
     * The middleware of the route as a request runs it: aliases and groups resolved, and sorted
     * by the priority of the HTTP kernel. The router learns those from the kernel once the kernel
     * is resolved, which every request does and a command, a queued job or a test may never do,
     * so the kernel is resolved first.
     *
     * @return array<array-key, mixed>
     */
    private function middlewareOf(Route $route): array
    {
        $container = Container::getInstance();

        if ($container->bound(HttpKernel::class)) {
            $container->make(HttpKernel::class);
        }

        return $this->router->gatherRouteMiddleware($route);
    }

    /**
     * The declaration of one route, such as the route a request matched.
     */
    public function declarationOf(Route $route): RouteDeclaration
    {
        $entries = $this->config->get('frontline-api.routes');

        return RouteDeclaration::resolve(
            $route,
            array_values(array_filter($this->middlewareOf($route), is_string(...))),
            $this->configEntry(is_array($entries) ? $entries : [], $route),
            $this->defaults(),
            $this->abilityMiddleware(),
        );
    }

    /**
     * The application's config entry for the route's name, or none.
     *
     * @param  array<array-key, mixed>  $entries
     * @return array<array-key, mixed>
     */
    private function configEntry(array $entries, Route $route): array
    {
        $entry = $entries[(string) $route->getName()] ?? [];

        if (! is_array($entry)) {
            throw InvalidRouteDeclaration::because((string) $route->getName(), 'has a config entry under frontline-api.routes that is no list of fields');
        }

        return $entry;
    }

    /**
     * @return array{limit_class: string|null, max_body_bytes: int, timeout_seconds: int, stream_timeout_seconds: int}
     */
    private function defaults(): array
    {
        $limitClass = $this->config->get('frontline-api.declaration.limit_class');

        return [
            'limit_class' => is_string($limitClass) ? $limitClass : null,
            'max_body_bytes' => $this->integer('frontline-api.declaration.max_body_bytes', 1048576),
            'timeout_seconds' => $this->integer('frontline-api.declaration.timeout_seconds', 30),
            'stream_timeout_seconds' => $this->integer('frontline-api.declaration.stream_timeout_seconds', 300),
        ];
    }

    /**
     * @return list<string>
     */
    private function abilityMiddleware(): array
    {
        $classes = $this->config->get('frontline-api.ability_middleware');

        return array_values(array_filter(is_array($classes) ? $classes : [], is_string(...)));
    }

    private function integer(string $key, int $shipped): int
    {
        $value = $this->config->get($key);

        return is_int($value) ? $value : $shipped;
    }
}
