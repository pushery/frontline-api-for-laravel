<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Exceptions;

use InvalidArgumentException;

/**
 * A route on the API host whose declaration the gateway could not be given: a field that does not
 * exist, a value outside its field's values, or fields that contradict each other.
 */
final class InvalidRouteDeclaration extends InvalidArgumentException
{
    public static function because(string $route, string $reason): self
    {
        return new self('The declaration of the route "'.$route.'" '.$reason.'.');
    }
}
