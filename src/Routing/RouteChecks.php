<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Routing;

use Illuminate\Routing\Route;
use LogicException;

/**
 * What the gateway or Laravel's router refuses in one route of a product sheet, one line each, beyond
 * what reading the declaration refuses: a name or a method the sheet cannot hold, no method at all, a
 * pattern longer than 512 characters, an empty segment or one outside what the gateway matches, an
 * optional parameter before the last segment, a parameter whose name starts with a digit, is longer
 * than 32 characters or is one Laravel's router keeps for itself, a parameter named twice, a
 * constraint the gateway's engine refuses or that is longer than 256 characters, a timeout above an
 * hour, and an ability on a route the gateway lets through without a key.
 *
 * The gateway takes a parameter name of up to 64 characters, and Laravel's router compiles a route
 * only once its first request arrives or `php artisan route:cache` runs. A name the gateway takes and
 * the router does not would pass the sheet and fail at that moment instead.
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
     * The form of NAME in words, as a refusal names it.
     */
    public const string NAME_RULE = '1 to 128 characters of a-z, 0-9, ".", "_" and "-" that starts with a letter or a digit';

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
     * The longest parameter name Laravel's router compiles, in characters.
     */
    private const int LONGEST_PARAMETER = 32;

    /**
     * @return list<string>
     */
    public static function refusals(RouteDeclaration $declaration): array
    {
        $entry = $declaration->entry;
        $refusals = [];

        if (preg_match(self::NAME, $entry['name']) !== 1) {
            $refusals[] = self::line($declaration, 'has a name outside '.self::NAME_RULE);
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
        $parameters = [];

        foreach ($segments as $at => $segment) {
            if ($segment === '') {
                $refusals[] = self::line($declaration, 'has an empty segment, which the gateway does not match');
            } elseif (preg_match('/\A\{([A-Za-z0-9_]+)(\??)\}\z/', $segment, $match) === 1) {
                if ($match[2] === '?' && $at !== $last) {
                    $refusals[] = self::line($declaration, 'has the optional parameter '.$segment.' before its last segment');
                }

                $refusal = self::parameterRefusal($match[1]);

                if ($refusal !== null) {
                    $refusals[] = self::line($declaration, 'has the parameter '.$segment.', '.$refusal);
                }

                $parameters[] = $match[1];
            } elseif (preg_match('/\A[A-Za-z0-9._~-]+\z/', $segment) !== 1) {
                $refusals[] = self::line($declaration, 'has the segment "'.$segment.'", where a segment holds A-Z, a-z, 0-9, ".", "_", "~" and "-", or one parameter that fills it');
            }
        }

        // An optional parameter shares its name with a required one: Laravel compiles both alike.
        foreach (array_unique(array_diff_key($parameters, array_unique($parameters))) as $name) {
            $refusals[] = self::line($declaration, 'names the parameter '.$name.' more than once, where the gateway and Laravel\'s router take each name once');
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
     * What the gateway takes in a route and never does as declared, one line each: a constraint that
     * takes a `/`, which the gateway checks against one segment of the path, so it takes the sheet
     * and still never reaches a value with a `/` in it, which Laravel would answer; a body limit above
     * 0 without a request media type; and request media types under a body limit of 0. The gateway
     * refuses every body of a route that takes no media type, and every body above the limit.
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

        $entry = $declaration->entry;

        if ($entry['max_body_bytes'] > 0 && $entry['media_types']['request'] === []) {
            $lines[] = self::line($declaration, 'takes a body of up to '.$entry['max_body_bytes'].' bytes but no media type for one, so the gateway refuses every body. Name the request media types, or set maxBodyBytes to 0');
        }

        if ($entry['max_body_bytes'] === 0 && $entry['media_types']['request'] !== []) {
            $lines[] = self::line($declaration, 'names request media types under a body limit of 0, so the gateway refuses every body. Set maxBodyBytes above 0, or name no request media type');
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

    /**
     * Why the gateway or Laravel's router refuses a parameter of this name, or null where both take
     * it. The name holds only A-Z, a-z, 0-9 and "_".
     */
    private static function parameterRefusal(string $name): ?string
    {
        return match (true) {
            preg_match('/\A[0-9]/', $name) === 1 => 'whose name starts with a digit, which neither the gateway nor Laravel\'s router takes',
            strlen($name) > self::LONGEST_PARAMETER => 'whose name of '.strlen($name).' characters is longer than the '.self::LONGEST_PARAMETER.' Laravel\'s router takes',
            self::routerRefuses($name) => 'whose name Laravel\'s router keeps for itself',
            default => null,
        };
    }

    /**
     * Whether the installed router refuses a path parameter of this name. Which names it keeps for
     * itself depends on its version: `_fragment` on every version Laravel 13 installs, `_firewall`
     * and `_firewall_context` from symfony/routing 8.2 on, so the router itself is asked. It refuses
     * with a `LogicException`, as it does a name that starts with a digit or runs past 32
     * characters, and any other exception is a fault the check passes on.
     */
    private static function routerRefuses(string $name): bool
    {
        try {
            new Route(['GET'], '{'.$name.'}', static fn (): null => null)->toSymfonyRoute()->compile();
        } catch (LogicException) {
            return true;
        }

        return false;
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
