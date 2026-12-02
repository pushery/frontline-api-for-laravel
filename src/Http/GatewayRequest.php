<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Http;

use Illuminate\Http\Request;

/**
 * What the gateway sent along with a request whose signature was valid: the request id, the public
 * identifier of the key and its tenant, and the name of the route the gateway checked.
 *
 * The values are there only after VerifyFrontlineSignature has accepted the request, so a header a
 * client set on its own is never read as the gateway's.
 */
final readonly class GatewayRequest
{
    public function __construct(
        public string $requestId,
        public ?string $keyId,
        public ?string $tenant,
        public string $route,
    ) {}

    /**
     * The gateway's values of a request, or null where its signature was not checked.
     */
    public static function of(Request $request): ?self
    {
        $values = $request->attributes->get(self::class);

        return $values instanceof self ? $values : null;
    }
}
