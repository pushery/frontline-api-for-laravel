<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Routing;

/**
 * Why the gateway lets a route through without a key: something else proves the caller.
 */
enum Reason: string
{
    /**
     * A third party signs its own requests, such as the events a payment provider sends.
     */
    case ForeignSignature = 'foreign_signature';

    /**
     * The URL carries Laravel's own signature.
     */
    case SignedUrl = 'signed_url';

    /**
     * A token in the path proves the caller, such as a download link.
     */
    case TokenInPath = 'token_in_path';

    /**
     * Anybody may call the route.
     */
    case Public = 'public';
}
