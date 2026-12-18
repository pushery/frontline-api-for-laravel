<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Http;

/**
 * Why a `Frontline-Cache` header grants no permission to keep a response: a value the canonical
 * serialization refuses, or a header set in more than one field line. Not caching is always safe,
 * so a gateway that keeps responses treats every one of these as no permission at all.
 */
enum CacheRefusal: string
{
    case MissingMaxAge = 'missing_max_age';
    case OutOfRange = 'out_of_range';
    case NotCanonical = 'not_canonical';
    case UnknownMember = 'unknown_member';
    case BadVary = 'bad_vary';
    case RepeatedHeader = 'repeated_header';
}
