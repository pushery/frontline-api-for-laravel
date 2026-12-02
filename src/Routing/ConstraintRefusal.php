<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Routing;

/**
 * Why a route constraint cannot go into a product sheet.
 *
 * @internal
 */
enum ConstraintRefusal: string
{
    /**
     * The gateway's engine, RE2, does not compile the expression, and the gateway would refuse the
     * whole sheet that carries it.
     */
    case Re2 = 're2';

    /**
     * Both engines compile the expression but read it differently, so the gateway and Laravel would
     * disagree about which paths the route matches.
     */
    case Reading = 'reading';

    /**
     * PHP does not compile the expression with the flags of Laravel's router, so the route matches
     * nothing in Laravel either.
     */
    case Invalid = 'invalid';
}
