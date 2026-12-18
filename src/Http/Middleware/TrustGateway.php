<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Pushery\FrontlineApi\Http\GatewayCheck;

/**
 * Trusts the gateway as the only proxy of a request it sent, right after the proxies the application
 * trusts are set and before the router matches the request. For that request the client address, the
 * public name and the scheme come from the gateway's `X-Forwarded-For`, `X-Forwarded-Host` and
 * `X-Forwarded-Proto`, and from nothing else, so a route on the public name of the API host matches
 * and every URL the application builds names that host with `https`. The trust holds to the end of
 * the request, its terminating callbacks included; Laravel's `TrustProxies` sets the trusted proxies
 * anew at the start of the next one.
 *
 * A request counts as the gateway's when it comes from an address in `frontline-api.gateway.addresses`
 * and carries a valid signature over those headers. Any other request keeps the proxies the
 * application trusts, so the host of the application behind its own proxies is untouched. The
 * signature is checked here against the longest timeout a route can declare, from the values as they
 * reached the application; the check on the route holds the route's own timeout and its name.
 */
final readonly class TrustGateway
{
    /**
     * The first twelve bytes of an IPv4-mapped IPv6 address, the form in which a web server reports an
     * IPv4 connection to a socket that takes both families.
     */
    private const string IPV4_MAPPED_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    public function __construct(private Repository $config, private Application $app) {}

    /**
     * @param  Closure(Request): mixed  $next
     * @return mixed the response of the rest of the stack, of whatever class the application answers with
     */
    public function handle(Request $request, Closure $next): mixed
    {
        $address = $request->server->get('REMOTE_ADDR');

        if (! is_string($address) || ! $this->isGatewayAddress($address) || ! GatewayCheck::signedBeforeRouting($request, $this->config, $this->app)) {
            return $next($request);
        }

        Request::setTrustedProxies([$address], Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PROTO);

        return $next($request);
    }

    /**
     * Whether the address is one the gateway connects from, compared in binary form, so that each
     * spelling of an IPv6 address counts as the same address, and an IPv4-mapped IPv6 address as the
     * IPv4 address it holds.
     */
    private function isGatewayAddress(string $address): bool
    {
        $packed = inet_pton($address);
        $addresses = $this->config->get('frontline-api.gateway.addresses');

        if ($packed === false || ! is_array($addresses)) {
            return false;
        }

        $connection = self::unmapped($packed);

        return array_any(array_filter($addresses, is_string(...)), static fn (string $gateway): bool => self::addressOf($gateway) === $connection);
    }

    /**
     * The binary form of an entry of `frontline-api.gateway.addresses`, or null for an entry that is
     * no IP address, such as a range, a name or an address with a port, which matches no connection.
     * An IPv4-mapped IPv6 address, such as `::ffff:192.0.2.10`, reads as the IPv4 address it holds.
     */
    public static function addressOf(string $entry): ?string
    {
        $packed = inet_pton(trim($entry));

        return $packed === false ? null : self::unmapped($packed);
    }

    /**
     * An address in binary form, an IPv4-mapped IPv6 address as the IPv4 address it holds, as
     * Symfony's IpUtils matches it for the proxies the application trusts.
     */
    private static function unmapped(string $packed): string
    {
        return str_starts_with($packed, self::IPV4_MAPPED_PREFIX) ? substr($packed, 12) : $packed;
    }
}
