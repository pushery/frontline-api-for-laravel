<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Testing;

use Illuminate\Container\Container;
use Pushery\FrontlineApi\Routing\RouteDeclarations;

/**
 * The check an application adds to its own suite, so that no route reaches the API host that the
 * gateway does not know, or knows otherwise than Laravel does. It returns one line per problem, each
 * naming the route and what is missing or wrong, and an empty list while every route on the API host
 * is declared completely. A route on another host or on none is none of its business, unless it
 * runs VerifyFrontlineSignature: the gateway does not know such a route, so the check names it.
 *
 * In Pest, `expect(RouteDeclarationCheck::problems())->toBe([]);` in a test of its own, and in
 * PHPUnit, `$this->assertSame([], RouteDeclarationCheck::problems());`.
 */
final class RouteDeclarationCheck
{
    /**
     * @return list<string>
     */
    public static function problems(): array
    {
        return Container::getInstance()->make(RouteDeclarations::class)->problems();
    }
}
