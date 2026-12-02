<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Routing;

/**
 * What the gateway does with a request to a route: check its key, or let it through without one.
 */
enum Behavior: string
{
    case Checked = 'checked';
    case Bypassed = 'bypassed';
}
