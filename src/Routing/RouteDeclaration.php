<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Routing;

use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Pushery\FrontlineApi\Exceptions\InvalidRouteDeclaration;
use Pushery\FrontlineApi\Limits\SecondLine;
use Pushery\FrontlineApi\Support\SheetValue;
use stdClass;

/**
 * The declaration of one route on the API host, resolved into its entry of the product sheet.
 *
 * A route and each of its groups write layers of declared fields under the action key `frontline`.
 * The layers apply in order, a later one winning, then the application's config entry for the
 * route's name, then the defaults. The ability is read from the middleware that enforces it, never
 * declared a second time. A field that does not exist and a value outside its field's values are
 * refused when the declaration is read, so that a typo never passes as a default.
 *
 * @internal
 */
final readonly class RouteDeclaration
{
    /**
     * The key of the route's action array that holds the layers.
     */
    public const string ACTION_KEY = 'frontline';

    /**
     * The media type a route takes and answers in unless it declares others.
     */
    private const string JSON_API = 'application/vnd.api+json';

    /**
     * @param  array{name: string, methods: list<string>, pattern: string, constraints: stdClass, ability: string|null, behavior: string, reason: string|null, effect: string, limit_class: string|null, guard_limit: array{per: string, per_minute: int}|null, max_body_bytes: int, media_types: array{request: list<string>, response: list<string>}, cache: bool, stream: bool, timeout_seconds: int, operation_header: string|null, operations: list<array{name: string, limit_class: string}>|null, stealth: bool}  $entry
     * @param  bool  $secondLine  whether the route runs the throttle of the second line, `throttle:frontline`, whose limits repeat the gateway's
     */
    private function __construct(public array $entry, public bool $anyAbility, public bool $secondLine) {}

    /**
     * One layer: the fields a call of `frontline()` was given, as the plain data `route:cache` keeps.
     *
     * @param  array<array-key, mixed>|null  $mediaTypes  `request` and `response`, each a list of media types, checked when the declaration is read
     * @param  array<array-key, mixed>|null  $operations  the names of the operations the gateway counts apart, each with its limit class, checked when the declaration is read
     * @return array<string, mixed>
     */
    public static function layer(
        ?Behavior $behavior = null,
        ?Reason $reason = null,
        ?Effect $effect = null,
        ?string $limitClass = null,
        ?GuardLimit $guardLimit = null,
        ?int $maxBodyBytes = null,
        ?array $mediaTypes = null,
        ?bool $cache = null,
        ?bool $stream = null,
        ?int $timeoutSeconds = null,
        ?string $operationHeader = null,
        ?bool $stealth = null,
        ?bool $anyAbility = null,
        ?array $operations = null,
    ): array {
        return array_filter([
            'behavior' => $behavior?->value,
            'reason' => $reason?->value,
            'effect' => $effect?->value,
            'limit_class' => $limitClass,
            'guard_limit' => $guardLimit?->toArray(),
            'max_body_bytes' => $maxBodyBytes,
            'media_types' => $mediaTypes,
            'cache' => $cache,
            'stream' => $stream,
            'timeout_seconds' => $timeoutSeconds,
            'operation_header' => $operationHeader === null ? null : strtolower($operationHeader),
            'stealth' => $stealth,
            'any_ability' => $anyAbility,
            'operations' => $operations,
        ], static fn (string|int|bool|array|null $value): bool => $value !== null);
    }

    /**
     * The route's entry: its layers, then the application's config entry, then the defaults.
     *
     * @param  list<string>  $middleware  the route's middleware as the router resolves it before it dispatches
     * @param  array<array-key, mixed>  $configEntry  the application's entry for the route's name
     * @param  array{limit_class: string|null, max_body_bytes: int, timeout_seconds: int, stream_timeout_seconds: int}  $defaults
     * @param  list<string>  $abilityMiddleware  the middleware classes whose parameters are ability names
     */
    public static function resolve(Route $route, array $middleware, array $configEntry, array $defaults, array $abilityMiddleware): self
    {
        $name = $route->getName();

        if ($name === null || $name === '') {
            throw InvalidRouteDeclaration::because('/'.ltrim($route->uri(), '/'), 'cannot be read: the route has no name');
        }

        $behavior = 'checked';
        $reason = null;
        $effect = null;
        $limitClass = null;
        $guardLimit = null;
        $maxBodyBytes = null;
        $mediaTypes = null;
        $cache = false;
        $stream = false;
        $timeout = null;
        $operationHeader = null;
        $operations = null;
        $stealth = false;
        $anyAbility = false;

        foreach (self::layersOf($route, $name, $configEntry) as $layer) {
            foreach ($layer as $field => $value) {
                match ($field) {
                    'behavior' => $behavior = DeclaredValue::oneOf($name, $field, $value, array_map(static fn (Behavior $case): string => $case->value, Behavior::cases())),
                    'reason' => $reason = DeclaredValue::oneOf($name, $field, $value, array_map(static fn (Reason $case): string => $case->value, Reason::cases())),
                    'effect' => $effect = DeclaredValue::oneOf($name, $field, $value, array_map(static fn (Effect $case): string => $case->value, Effect::cases())),
                    'limit_class' => $limitClass = DeclaredValue::text($name, $field, $value, DeclaredValue::LIMIT_CLASS, 'a lower-case letter followed by up to 31 of a-z, 0-9 and "_"'),
                    'guard_limit' => $guardLimit = DeclaredValue::guardLimit($name, $value),
                    'max_body_bytes' => $maxBodyBytes = DeclaredValue::integer($name, $field, $value, 0, SheetValue::LARGEST_INTEGER),
                    'media_types' => $mediaTypes = DeclaredValue::mediaTypes($name, $value),
                    'cache' => $cache = DeclaredValue::boolean($name, $field, $value),
                    'stream' => $stream = DeclaredValue::boolean($name, $field, $value),
                    'timeout_seconds' => $timeout = DeclaredValue::integer($name, $field, $value, 1, RouteChecks::LONGEST_TIMEOUT_SECONDS),
                    'operation_header' => $operationHeader = DeclaredValue::text($name, $field, is_string($value) ? strtolower($value) : $value, DeclaredValue::OPERATION_HEADER, 'a header name of up to 64 characters of a-z, 0-9 and "-" that starts with a letter or a digit, in any case'),
                    'stealth' => $stealth = DeclaredValue::boolean($name, $field, $value),
                    'any_ability' => $anyAbility = DeclaredValue::boolean($name, $field, $value),
                    'operations' => $operations = DeclaredValue::operations($name, $value),
                    default => throw InvalidRouteDeclaration::because($name, 'names the field "'.$field.'", which a declaration does not have'),
                };
            }
        }

        if ($behavior === 'bypassed' && ($reason === null || $guardLimit === null)) {
            throw InvalidRouteDeclaration::because($name, 'lets the route through without a key, and that needs a reason and a guard limit');
        }

        if ($behavior === 'checked' && ($reason !== null || $guardLimit !== null)) {
            throw InvalidRouteDeclaration::because($name, 'gives a checked route a reason or a guard limit, which only a bypassed route has');
        }

        if ($behavior === 'bypassed' && $limitClass !== null) {
            throw InvalidRouteDeclaration::because($name, 'gives a bypassed route the limit class "'.$limitClass.'", which only a checked route has');
        }

        if ($behavior === 'bypassed' && ($operationHeader !== null || $operations !== null)) {
            throw InvalidRouteDeclaration::because($name, 'gives a bypassed route an operation header or operations, which only a checked route has');
        }

        if (($operationHeader === null) !== ($operations === null)) {
            throw InvalidRouteDeclaration::because($name, 'declares '.($operations === null ? 'an operation header without operations' : 'operations without an operation header').', where the gateway takes both or neither');
        }

        $parameter = $guardLimit === null ? null : self::guardedParameter($guardLimit['per']);

        if ($parameter !== null && ! in_array($parameter, $route->parameterNames(), true)) {
            throw InvalidRouteDeclaration::because($name, 'limits per the parameter "'.$parameter.'", which the route does not have');
        }

        $methods = array_values(array_map(strtoupper(...), $route->methods()));
        // A declaration that sets one of the body limit and the request media types leaves the
        // other to follow it, and one that sets neither leaves both to the methods: the gateway
        // refuses every body of a route that takes no media type, and every body above the limit.
        $maxBodyBytes ??= match (true) {
            $mediaTypes !== null => $mediaTypes['request'] === [] ? 0 : $defaults['max_body_bytes'],
            array_intersect($methods, ['POST', 'PUT', 'PATCH']) !== [] => $defaults['max_body_bytes'],
            default => 0,
        };

        return new self([
            'name' => $name,
            'methods' => $methods,
            'pattern' => '/'.ltrim($route->uri(), '/'),
            // Laravel adds every global pattern to every route, and ignores one whose parameter the
            // route does not have; the gateway refuses a sheet with such a constraint.
            'constraints' => (object) array_intersect_key($route->wheres, array_flip(array_filter($route->parameterNames(), is_string(...)))),
            'ability' => $anyAbility ? null : self::abilityOf($name, $middleware, $abilityMiddleware),
            'behavior' => $behavior,
            'reason' => $reason,
            'effect' => $effect ?? self::effectOf($methods),
            'limit_class' => $limitClass ?? ($behavior === 'checked' ? $defaults['limit_class'] : null),
            'guard_limit' => $guardLimit,
            'max_body_bytes' => $maxBodyBytes,
            'media_types' => $mediaTypes ?? ['request' => $maxBodyBytes > 0 ? [self::JSON_API] : [], 'response' => [self::JSON_API]],
            'cache' => $cache,
            'stream' => $stream,
            'timeout_seconds' => $timeout ?? ($stream ? $defaults['stream_timeout_seconds'] : $defaults['timeout_seconds']),
            'operation_header' => $operationHeader,
            'operations' => $operations,
            'stealth' => $stealth,
        ], $anyAbility, self::runsTheSecondLine($middleware));
    }

    /**
     * The layers the route and its groups wrote, in the order they apply, and the config entry last.
     *
     * @param  array<array-key, mixed>  $configEntry
     * @return list<array<array-key, mixed>>
     */
    private static function layersOf(Route $route, string $name, array $configEntry): array
    {
        $written = $route->getAction(self::ACTION_KEY) ?? [];

        if (! is_array($written) || ! array_is_list($written)) {
            throw InvalidRouteDeclaration::because($name, 'holds no list of layers under the action key "'.self::ACTION_KEY.'"');
        }

        $layers = [];

        foreach ([...$written, $configEntry] as $layer) {
            if (! is_array($layer)) {
                throw InvalidRouteDeclaration::because($name, 'holds a layer that is no list of fields');
            }

            $layers[] = $layer;
        }

        return $layers;
    }

    /**
     * The one ability the route's ability middleware names, or null for none.
     *
     * @param  list<string>  $middleware
     * @param  list<string>  $abilityMiddleware
     */
    private static function abilityOf(string $name, array $middleware, array $abilityMiddleware): ?string
    {
        $abilities = [];

        foreach ($middleware as $item) {
            $colon = strpos($item, ':');

            if ($colon === false || ! in_array(substr($item, 0, $colon), $abilityMiddleware, true)) {
                continue;
            }

            foreach (explode(',', substr($item, $colon + 1)) as $ability) {
                $abilities[] = DeclaredValue::text($name, 'ability', $ability, DeclaredValue::ABILITY, 'an ability of up to 64 characters of a-z, 0-9, ".", "_", ":" and "-" that starts with a letter or a digit');
            }
        }

        $abilities = array_values(array_unique($abilities));

        if (count($abilities) > 1) {
            throw InvalidRouteDeclaration::because($name, 'asks its middleware for the abilities "'.implode('", "', $abilities).'", where a route carries one');
        }

        return $abilities[0] ?? null;
    }

    /**
     * Whether the route runs the throttle of the second line: Laravel's `ThrottleRequests`, or a class
     * of it such as `ThrottleRequestsWithRedis`, with the limiter the second line registers.
     *
     * @param  list<string>  $middleware
     */
    private static function runsTheSecondLine(array $middleware): bool
    {
        foreach ($middleware as $item) {
            $colon = strpos($item, ':');

            if ($colon !== false && is_a(substr($item, 0, $colon), ThrottleRequests::class, true) && explode(',', substr($item, $colon + 1))[0] === SecondLine::LIMITER) {
                return true;
            }
        }

        return false;
    }

    /**
     * The strongest effect among the methods: a delete, then a write, then a read.
     *
     * @param  list<string>  $methods
     */
    private static function effectOf(array $methods): string
    {
        return match (true) {
            in_array('DELETE', $methods, true) => 'delete',
            array_intersect($methods, ['POST', 'PUT', 'PATCH']) !== [] => 'write',
            default => 'read',
        };
    }

    private static function guardedParameter(string $per): ?string
    {
        return str_starts_with($per, 'parameter:') ? substr($per, strlen('parameter:')) : null;
    }
}
