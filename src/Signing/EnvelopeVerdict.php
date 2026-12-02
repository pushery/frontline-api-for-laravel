<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Signing;

/**
 * What the check of an envelope finds: no signature by a configured key, a signature that does not
 * match, a valid one, or an envelope the check cannot read.
 *
 * @internal
 */
enum EnvelopeVerdict: string
{
    case Malformed = 'malformed';
    case UnknownKey = 'unknown_key';
    case Mismatch = 'mismatch';
    case Valid = 'valid';
}
