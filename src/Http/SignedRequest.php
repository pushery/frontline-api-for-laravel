<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Http;

use Illuminate\Http\Request;

/**
 * The values of a request that the gateway's signature covers, apart from the time of signing.
 *
 * Laravel reads each one from what reached it, never from what the framework derived from it: the
 * method from the request line, the raw `Host` header, the request target as `REQUEST_URI` holds it,
 * and the raw values of the gateway's headers. A value the request does not carry is null.
 *
 * @internal
 */
final readonly class SignedRequest
{
    public function __construct(
        public string $requestId,
        public string $method,
        public string $host,
        public string $target,
        public ?string $keyId,
        public ?string $tenant,
        public string $route,
        public ?string $forwardedFor,
        public string $forwardedHost,
        public string $forwardedProto,
    ) {}

    /**
     * The values the gateway signed, read from what reached the application.
     */
    public static function of(Request $request): self
    {
        $target = $request->server->get('REQUEST_URI');

        return new self(
            requestId: self::header($request, 'Frontline-Request-Id') ?? '',
            method: $request->getRealMethod(),
            host: strtolower(self::header($request, 'Host') ?? ''),
            target: is_string($target) ? $target : '',
            keyId: self::header($request, 'Frontline-Key'),
            tenant: self::header($request, 'Frontline-Tenant'),
            route: self::header($request, 'Frontline-Route') ?? '',
            forwardedFor: self::header($request, 'X-Forwarded-For'),
            forwardedHost: self::header($request, 'X-Forwarded-Host') ?? '',
            forwardedProto: self::header($request, 'X-Forwarded-Proto') ?? '',
        );
    }

    /**
     * A header as it was sent, or null where it was not sent or sent empty.
     */
    private static function header(Request $request, string $name): ?string
    {
        $value = $request->headers->get($name);

        return $value === null || $value === '' ? null : $value;
    }
}
