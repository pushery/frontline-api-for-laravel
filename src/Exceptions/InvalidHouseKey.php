<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Exceptions;

use InvalidArgumentException;
use Pushery\FrontlineApi\Keys\HouseKeyRefusal;

/**
 * A value that is no key in the house format, with the rule it breaks.
 *
 * The message names the reason and never the value, so the exception can be logged and counted
 * without writing a key, or a mistyped one, into a log.
 */
final class InvalidHouseKey extends InvalidArgumentException
{
    public function __construct(public readonly HouseKeyRefusal $reason)
    {
        parent::__construct('The value is no key in the house format: '.$reason->value.'.');
    }
}
