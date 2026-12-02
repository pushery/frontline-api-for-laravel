<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Http;

/**
 * What the check of the gateway's signature finds, in the order its checks run. Every verdict but
 * `Valid` is answered like an unknown path.
 *
 * @internal
 */
enum SignatureVerdict: string
{
    case Missing = 'missing';
    case Malformed = 'malformed';
    case Future = 'future';
    case Expired = 'expired';
    case Mismatch = 'mismatch';
    case Valid = 'valid';
}
