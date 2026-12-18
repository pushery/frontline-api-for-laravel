<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Testing;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Pushery\FrontlineApi\Http\GatewaySignature;
use Pushery\FrontlineApi\Http\SignedRequest;
use RuntimeException;
use SensitiveParameter;

/**
 * The headers the gateway sends with a request it forwards, signed with the secret it shares with
 * the application, so that a test reaches a route on the API host with the signature check on.
 *
 * The signature is made by the same code the check verifies with. Every header the test does not
 * name gets the value the gateway would send: a fresh request id, the current time, a documentation
 * address as the client, the route Laravel matches for the method and URL, and the URL's host as
 * the public name. Where the test names a public name, the route is the one Laravel matches on that
 * name and with the public scheme, as the gateway's trust has it match a request sent to another
 * name of the application.
 */
final class GatewayHeaders
{
    /**
     * The headers for one request, to pass to `withHeaders()` before sending that same request.
     *
     * A refused case changes what it needs: a time older than the route's timeout, another secret, or
     * one header changed after signing.
     *
     * @param  string  $url  the full URL the test sends the request to, with the host of the API
     * @param  string|null  $route  the name of the route the gateway checked; by default the route Laravel matches, on the public name and with the public scheme where the test names a public name, and an empty name for a request the gateway sends without one, as in observe mode
     * @param  string|null  $clientAddress  the client's address; null for the gateway's own health probe
     * @return array<string, string>
     */
    public static function for(
        string $method,
        string $url,
        #[SensitiveParameter] string $secret,
        ?string $route = null,
        ?string $keyId = null,
        ?string $tenant = null,
        ?int $time = null,
        ?string $requestId = null,
        ?string $clientAddress = '203.0.113.10',
        ?string $publicHost = null,
        string $publicProto = 'https',
        #[SensitiveParameter] ?string $previousSecret = null,
    ): array {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['host'])) {
            throw new InvalidArgumentException('The URL "'.$url.'" names no host, and the gateway signs the host a request is sent to.');
        }

        $host = strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
        $target = ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
        $method = strtoupper($method);

        $signed = new SignedRequest(
            requestId: $requestId ?? Str::uuid7()->toString(),
            method: $method,
            host: $host,
            target: $target,
            keyId: $keyId,
            tenant: $tenant,
            route: $route ?? self::matchedRoute($method, $publicHost === null ? $url : $publicProto.'://'.$publicHost.$target),
            forwardedFor: $clientAddress,
            forwardedHost: $publicHost ?? $host,
            forwardedProto: $publicProto,
        );

        $headers = [
            'Frontline-Request-Id' => $signed->requestId,
            'Frontline-Key' => $signed->keyId,
            'Frontline-Tenant' => $signed->tenant,
            'Frontline-Route' => $signed->route === '' ? null : $signed->route,
            'X-Forwarded-For' => $signed->forwardedFor,
            'X-Forwarded-Host' => $signed->forwardedHost,
            'X-Forwarded-Proto' => $signed->forwardedProto,
            GatewaySignature::HEADER => GatewaySignature::header($time ?? Date::now()->getTimestamp(), $signed, $secret, $previousSecret),
        ];

        $sent = [];

        foreach ($headers as $name => $value) {
            if ($value !== null) {
                $sent[$name] = $value;
            }
        }

        return $sent;
    }

    /**
     * The name of the route Laravel matches for the method and the URL, or an empty name where no
     * route matches, which no route on the API host carries.
     */
    private static function matchedRoute(string $method, string $url): string
    {
        try {
            return (string) Container::getInstance()->make(Router::class)->getRoutes()->match(Request::create($url, $method))->getName();
        } catch (RuntimeException) {
            return '';
        }
    }
}
