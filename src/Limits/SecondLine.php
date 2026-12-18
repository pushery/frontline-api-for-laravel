<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Limits;

use Closure;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Container\Container;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\RateLimiter;
use Pushery\FrontlineApi\Contracts\TierSource;
use Pushery\FrontlineApi\Exceptions\InvalidRouteDeclaration;
use Pushery\FrontlineApi\Exceptions\SourceNotRegistered;
use Pushery\FrontlineApi\Http\GatewayRequest;
use Pushery\FrontlineApi\Keys\Key;
use Pushery\FrontlineApi\Routing\OperationHeader;
use Pushery\FrontlineApi\Routing\RouteDeclarations;
use Pushery\FrontlineApi\Support\SheetJson;
use Pushery\FrontlineApi\Tiers\ClassLimits;
use Pushery\FrontlineApi\Tiers\Counter;

/**
 * Laravel's own limits behind the gateway: a second line that counts with the numbers of the tiers
 * the product sheet carries, read from the tier source on every request, so the two lines never
 * disagree and a changed tier counts at once.
 *
 * Register it once, in the `boot` method of a service provider, with the way to tell the tier of a
 * request's caller, and name it on the routes of the API host with `throttle:frontline`. It counts
 * the way the gateway counts, in calendar minutes and seconds:
 *
 * - a request with a key by the counters the caller's tier holds for the route's limit class, per
 *   key and per tenant as the gateway sent them, a key without a tenant on a class that counts only
 *   tenants by the tenant's numbers, and the writes of a route that writes or deletes by
 *   `writes_per_minute`, where 0 refuses every write;
 * - a request on a route the gateway lets through without a key by the route's guard limit, per
 *   client address or per value of the named parameter, every request without a value for it
 *   together.
 *
 * A request the gateway sends without a key on a route that takes one, as observe mode sends one
 * whose key the gateway does not know yet, such as a key issued after the last key sheet it read,
 * counts by the key the application checked it with, where the registration names the way to it, and
 * by nothing otherwise.
 *
 * On a route with operations, a request that sends a header its operation rests on more than once,
 * and on a route whose operations follow the Model Context Protocol one that names no version whose
 * headers name its operation, or an `Mcp-Name` in Base64 that does not decode, counts against nothing.
 * It gets the gateway's 400 `malformed_request` with that header as its source, the answer the gateway
 * gives it outside observe mode, because the application runs the operation it reads, whatever class
 * the request would count in (see {@see OperationHeader::faultOf()}).
 *
 * A refusal names the wait until its window ends, the calendar minute or second, as the
 * gateway's does. Where a limit per second and one per minute refuse the same request, it names
 * the second's, since the limits per second come first (below), while the gateway names the
 * minute's, the longer wait.
 *
 * Each number grows by the margin, 10 percent by default and rounded up, against the clocks of the
 * gateway and of the application not agreeing to the second, and a limit per second counts twice its
 * number, because a second of the application can hold the end of one second of the gateway and the
 * start of the next. So the second line stops a caller only where the gateway did not count. Laravel's `ThrottleRequests` checks every limit before it counts
 * any, so a refused request costs nothing, as at the gateway. `ThrottleRequestsWithRedis`, which
 * `throttleWithRedis()` switches on, counts each limit as it checks it, so the limits per second come
 * first: a request one of them refuses costs nothing that outlasts its second, while one a limit per
 * minute refuses still counts against the limits checked before it. How many requests run at once is
 * the gateway's to limit.
 */
final class SecondLine
{
    /**
     * The name the routes give the limiter, as `throttle:frontline`.
     */
    public const string LIMITER = 'frontline';

    /**
     * The margin each number grows by while the registration names none, in percent.
     */
    public const int DEFAULT_MARGIN_PERCENT = 10;

    /**
     * @param  Closure(Request): (string|null)  $tierOf  the name of the tier of the request's caller, or null for a caller without one
     * @param  (Closure(Request): (Key|null))|null  $keyOf  the key the application checked the request with, as its key source writes it, or null where it checked none; asked only for a request the gateway sent without a key
     */
    public static function register(Closure $tierOf, int $marginPercent = self::DEFAULT_MARGIN_PERCENT, ?Closure $keyOf = null): void
    {
        RateLimiter::for(self::LIMITER, static fn (Request $request): Limit|array|Response => self::limits($request, $tierOf, max(0, $marginPercent), $keyOf));
    }

    /**
     * The limits the request counts against, or no limit where nothing counts it, or the gateway's
     * refusal of a request on a route with operations that names none the limits could rely on.
     * A route whose declaration cannot be read counts against nothing, so that a mistake in the
     * configuration leaves the route open rather than refusing every request:
     * `php artisan frontline:routes --check` names that declaration, and the product sheet does not
     * go out while it stands. The same holds for every request while no tier source is registered,
     * which the route check names as well.
     *
     * @param  Closure(Request): (string|null)  $tierOf
     * @param  (Closure(Request): (Key|null))|null  $keyOf
     * @return Limit|list<Limit>|Response
     */
    private static function limits(Request $request, Closure $tierOf, int $margin, ?Closure $keyOf): Limit|array|Response
    {
        $route = $request->route();

        if (! $route instanceof Route) {
            return Limit::none();
        }

        try {
            $entry = Container::getInstance()->make(RouteDeclarations::class)->declarationOf($route)->entry;
        } catch (InvalidRouteDeclaration) {
            return Limit::none();
        }

        $now = Date::now()->getTimestamp();
        $second = self::window('s', $now);
        $minute = self::window('m', intdiv($now, 60));

        if ($entry['behavior'] === 'bypassed') {
            $guard = $entry['guard_limit'];
            $by = $guard === null ? null : self::guardedValue($request, $route, $guard['per']);

            return $guard === null || $by === null ? Limit::none() : [self::perCalendarMinute(self::grown($guard['per_minute'], $margin), $now)->by('guard:'.$entry['name'].':'.$by.$minute)];
        }

        $gateway = GatewayRequest::of($request);
        $fault = $entry['operation_header'] === null ? null : OperationHeader::faultOf($request, $entry['operation_header']);

        if ($gateway instanceof GatewayRequest && $fault !== null) {
            return self::malformed($fault, $gateway->requestId);
        }

        $class = self::classLimits($tierOf($request), self::countedClass($request, $entry['limit_class'], $entry['operation_header'], $entry['operations']));

        if (! $gateway instanceof GatewayRequest || ! $class instanceof ClassLimits) {
            return Limit::none();
        }

        [$keyId, $tenant] = self::caller($request, $gateway, $keyOf);
        $writes = in_array($entry['effect'], ['write', 'delete'], true);
        $seconds = [];
        $minutes = [];
        $writesPerMinute = [];
        // A class that counts only tenants counts a key that acts for none by the tenant's numbers,
        // as the gateway does, so that no key passes a class uncounted.
        [$keyCounter, $tenantCounter] = ! $class->key instanceof Counter && $tenant === null ? [$class->tenant, null] : [$class->key, $class->tenant];

        foreach (['key' => [$keyCounter, $keyId], 'tenant' => [$tenantCounter, $tenant]] as $subject => [$counter, $id]) {
            if (! $counter instanceof Counter || $id === null) {
                continue;
            }

            $by = 'class:'.$class->class.':'.$subject.':'.$id;
            // A second of the application can hold the end of one second of the gateway and the start
            // of the next, so twice the number reaches it while the gateway refuses none of them.
            $seconds[] = Limit::perSecond(self::grown(2 * $counter->perSecond, $margin))->by($by.$second);
            $minutes[] = self::perCalendarMinute(self::grown($counter->perMinute, $margin), $now)->by($by.$minute);

            if ($writes) {
                // Laravel lets the first request through a limit of none; the gateway refuses it.
                if ($counter->writesPerMinute === 0) {
                    throw new ThrottleRequestsException('Too Many Attempts.', null, self::untilTheMinuteEnds($now));
                }

                $writesPerMinute[] = self::perCalendarMinute(self::grown($counter->writesPerMinute, $margin), $now)->by($by.self::window('w', intdiv($now, 60)));
            }
        }

        // ThrottleRequestsWithRedis counts each limit as it checks it, so the limits per second come
        // first: a request one of them refuses has then cost nothing that outlasts its second.
        $limits = [...$seconds, ...$minutes, ...$writesPerMinute];

        return $limits === [] ? Limit::none() : $limits;
    }

    /**
     * The identifier of the key and the tenant a request counts for: the ones the gateway sent, and
     * for a request it sent without a key, the ones of the key the application checked it with, where
     * the registration names the way to it. Such a key counts under its own identifier, as the
     * gateway's would once the gateway knows it.
     *
     * @param  (Closure(Request): (Key|null))|null  $keyOf
     * @return array{string|null, string|null}
     */
    private static function caller(Request $request, GatewayRequest $gateway, ?Closure $keyOf): array
    {
        $key = $gateway->keyId === null && $keyOf instanceof Closure ? $keyOf($request) : null;

        return $key instanceof Key ? [$key->id, $key->tenant] : [$gateway->keyId, $gateway->tenant];
    }

    /**
     * The part of a key that names its window: the kind of the window and whether its number is even.
     * Each window counts under its own key, and that key comes back two windows later, when the entry
     * it counted in has expired with its window. A database or a file store keeps an expired entry
     * until its key is read again, so it holds two windows of each limit and caller, not one entry
     * for every window there has been.
     */
    private static function window(string $kind, int $number): string
    {
        return ':'.$kind.($number % 2);
    }

    /**
     * A limit per calendar minute. Laravel's rate limiter names the wait of a refusal from the
     * first request a limit counted, so the limit lasts from that request to the end of its
     * minute, and the wait ends with the window, as the gateway's does.
     */
    private static function perCalendarMinute(int $maxAttempts, int $now): Limit
    {
        return new Limit('', $maxAttempts, 60 - $now % 60);
    }

    /**
     * The headers of a refusal that waits until the calendar minute ends, as Laravel's throttle
     * middleware writes them for a limit.
     *
     * @return array{'Retry-After': int, 'X-RateLimit-Reset': int}
     */
    private static function untilTheMinuteEnds(int $now): array
    {
        $wait = 60 - $now % 60;

        return ['Retry-After' => $wait, 'X-RateLimit-Reset' => $now + $wait];
    }

    /**
     * The limit class the request counts against: the class of the operation it names on a route with
     * operations, and the route's own for every other request, `other` included.
     *
     * @param  list<array{name: string, limit_class: string}>|null  $operations
     */
    private static function countedClass(Request $request, ?string $routeClass, ?string $header, ?array $operations): ?string
    {
        $operation = $header === null ? null : OperationHeader::operationOf($request, $header);

        foreach ($operations ?? [] as $declared) {
            if ($declared['name'] === $operation) {
                return $declared['limit_class'];
            }
        }

        return $routeClass;
    }

    /**
     * The gateway's answer to a request on a route with operations that names none the limits could
     * rely on, through the header given: 400 with the error `malformed_request`, that header its
     * source.
     */
    private static function malformed(string $header, string $requestId): Response
    {
        return new Response(SheetJson::encode(['errors' => [[
            'status' => '400',
            'code' => 'malformed_request',
            'title' => 'Malformed request',
            'detail' => 'The request could not be read. Check the request line, the headers, the query and the body.',
            'source' => ['header' => $header],
            'meta' => ['request_id' => $requestId],
        ]]]), 400, [
            'Cache-Control' => 'no-store, private',
            'Content-Type' => 'application/vnd.api+json',
            'Request-Id' => $requestId,
        ]);
    }

    /**
     * The limits the tier of the given name holds for the limit class, read from the tier source
     * now, or none while no tier source is registered.
     */
    private static function classLimits(?string $tier, ?string $class): ?ClassLimits
    {
        if ($tier === null || $class === null) {
            return null;
        }

        try {
            $source = Container::getInstance()->make(TierSource::class);
        } catch (SourceNotRegistered) {
            return null;
        }

        foreach ($source->tiers() as $candidate) {
            if ($candidate->name !== $tier) {
                continue;
            }

            foreach ($candidate->limits as $limits) {
                if ($limits->class === $class) {
                    return $limits;
                }
            }
        }

        return null;
    }

    /**
     * What a guard limit counts a request by: its client address, or the value of the named parameter
     * as the path gave it. A request without a value for the parameter, as on a route whose last
     * parameter is optional, counts under the empty one, so all of them share one counter of the
     * route, as at the gateway. A path segment is never empty, so no value meets the empty one.
     */
    private static function guardedValue(Request $request, Route $route, string $per): ?string
    {
        if ($per === 'ip') {
            return $request->ip();
        }

        $value = $route->originalParameter(substr($per, strlen('parameter:')));

        return is_string($value) ? $value : '';
    }

    private static function grown(int $number, int $margin): int
    {
        return (int) ceil($number * (100 + $margin) / 100);
    }
}
