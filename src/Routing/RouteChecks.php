<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Routing;

/**
 * What the gateway refuses in one route of a product sheet, one line each, beyond what reading the
 * declaration refuses: a name or a method the sheet cannot hold, no method at all, a pattern longer
 * than 512 characters, an empty segment or one outside what the gateway matches, an optional
 * parameter before the last segment, a constraint the gateway's engine refuses or that is longer
 * than 256 characters, a timeout above an hour, and an ability on a route the gateway lets through
 * without a key.
 *
 * @internal
 */
final class RouteChecks
{
    /**
     * The methods the gateway serves on the API host.
     */
    public const array METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * The form of a route's name, as the protocol writes it.
     */
    public const string NAME = '/\A[a-z0-9][a-z0-9._-]{0,127}\z/';

    /**
     * The longest pattern the gateway takes, in characters.
     */
    private const int LONGEST_PATTERN = 512;

    /**
     * The longest timeout the gateway takes, in seconds.
     */
    public const int LONGEST_TIMEOUT_SECONDS = 3600;

    /**
     * The longest constraint the gateway takes, in characters.
     */
    private const int LONGEST_CONSTRAINT = 256;

    /**
     * @return list<string>
     */
    public static function refusals(RouteDeclaration $declaration): array
    {
        $entry = $declaration->entry;
        $refusals = [];

        if (preg_match(self::NAME, $entry['name']) !== 1) {
            $refusals[] = self::line($declaration, 'has a name outside 1 to 128 characters of a-z, 0-9, ".", "_" and "-" that starts with a letter or a digit');
        }

        // Laravel registers a route for an empty list of methods, and the product sheet lists at least one.
        if ($entry['methods'] === []) {
            $refusals[] = self::line($declaration, 'serves no method, where the gateway takes a route with at least one');
        }

        $methods = array_values(array_diff($entry['methods'], self::METHODS));

        if ($methods !== []) {
            $refusals[] = self::line($declaration, 'serves '.implode(', ', $methods).', where the API host takes GET, HEAD, POST, PUT, PATCH and DELETE');
        }

        if (mb_strlen($entry['pattern'], 'UTF-8') > self::LONGEST_PATTERN) {
            $refusals[] = self::line($declaration, 'has a pattern of '.mb_strlen($entry['pattern'], 'UTF-8').' characters, above the '.self::LONGEST_PATTERN.' the gateway takes');
        }

        // The root is the one pattern without a segment; every other segment holds at least one character.
        $segments = $entry['pattern'] === '/' ? [] : explode('/', ltrim($entry['pattern'], '/'));
        $last = array_key_last($segments);

        foreach ($segments as $at => $segment) {
            if ($segment === '') {
                $refusals[] = self::line($declaration, 'has an empty segment, which the gateway does not match');
            } elseif (preg_match('/\A\{\w+\?\}\z/', $segment) === 1 && $at !== $last) {
                $refusals[] = self::line($declaration, 'has the optional parameter '.$segment.' before its last segment');
            } elseif (preg_match('/\A(?:\{\w+\??\}|[A-Za-z0-9._~-]+)\z/', $segment) !== 1) {
                $refusals[] = self::line($declaration, 'has the segment "'.$segment.'", where a segment holds A-Z, a-z, 0-9, ".", "_", "~" and "-", or one parameter that fills it');
            }
        }

        foreach (get_object_vars($entry['constraints']) as $parameter => $expression) {
            $refusal = is_string($expression) ? self::constraintRefusal($expression) : 'which is no expression';

            if ($refusal !== null) {
                $refusals[] = self::line($declaration, 'constrains '.$parameter.' with an expression '.$refusal);
            }
        }

        if ($entry['timeout_seconds'] > self::LONGEST_TIMEOUT_SECONDS) {
            $refusals[] = self::line($declaration, 'waits up to '.$entry['timeout_seconds'].' seconds, above the '.self::LONGEST_TIMEOUT_SECONDS.' the gateway takes');
        }

        if ($entry['behavior'] === 'bypassed' && $entry['ability'] !== null) {
            $refusals[] = self::line($declaration, 'lets requests through without a key, and its middleware still asks for the ability "'.$entry['ability'].'"');
        }

        return $refusals;
    }

    /**
     * A parameter the gateway never matches as Laravel does, one line each: a constraint that takes a
     * `/`. The gateway checks a constraint against one segment of the path, so it takes the sheet and
     * still never reaches a value with a `/` in it, which Laravel would answer.
     *
     * @return list<string>
     */
    public static function unreachable(RouteDeclaration $declaration): array
    {
        $lines = [];

        foreach (get_object_vars($declaration->entry['constraints']) as $parameter => $expression) {
            if (is_string($expression) && self::constraintRefusal($expression) === null && Constraint::admitsSlash($expression)) {
                $lines[] = self::line($declaration, 'constrains '.$parameter.' with an expression that takes a "/", while the gateway matches a parameter against one segment of the path');
            }
        }

        return $lines;
    }

    /**
     * A problem of the route as one sentence, naming the route, its methods and its pattern.
     */
    public static function line(RouteDeclaration $declaration, string $problem): string
    {
        $entry = $declaration->entry;

        return 'The route "'.$entry['name'].'" ('.ltrim(implode(', ', $entry['methods']).' '.$entry['pattern']).') '.$problem.'.';
    }

    private static function constraintRefusal(string $expression): ?string
    {
        if (mb_strlen($expression, 'UTF-8') > self::LONGEST_CONSTRAINT) {
            return 'of more than '.self::LONGEST_CONSTRAINT.' characters, the most the gateway takes';
        }

        return match (Constraint::refusal($expression)) {
            ConstraintRefusal::Re2 => 'that RE2, the engine of the gateway, does not compile',
            ConstraintRefusal::Reading => 'that the gateway would read otherwise than Laravel does',
            ConstraintRefusal::Invalid => 'that PHP does not compile, so the route matches nothing in Laravel either',
            null => null,
        };
    }
}
