<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Http;

/**
 * Why a `Frontline-Cache` value grants no permission to keep a response. Not caching is always
 * safe, so the gateway treats every one of these as no permission at all.
 */
enum CacheRefusal: string
{
    case MissingMaxAge = 'missing_max_age';
    case OutOfRange = 'out_of_range';
    case NotCanonical = 'not_canonical';
    case UnknownMember = 'unknown_member';
    case BadVary = 'bad_vary';
}
