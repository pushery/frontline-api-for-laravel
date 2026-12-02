<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Routing;

/**
 * Checks a route parameter's constraint against the regular expressions the gateway and Laravel
 * read alike.
 *
 * The gateway compiles every constraint with RE2, on its own and anchored, and refuses a product
 * sheet as a whole when one does not compile. Laravel compiles the same expression with PCRE2. The
 * check refuses what RE2 does not compile, and what both compile but read differently, before a
 * sheet is published.
 *
 * @internal
 */
final class Constraint
{
    /**
     * The escapes PCRE2 reads and RE2 does not compile: `\h`, `\H`, `\V`, `\R`, `\K`, `\Z`, `\G`,
     * `\N`, `\X`, `\e`, `\c`, `\o`, `\g`, `\k`, `\C`, and an `\E` without its `\Q`.
     */
    private const string ESCAPES_RE2_REFUSES = 'hHVRKZGNXecogkCE';

    /**
     * The escapes that stand for a class of their own inside a class, rather than for one character:
     * `\d`, `\D`, `\w`, `\W`, `\s`, `\S` and the Unicode properties `\p` and `\P`.
     */
    private const string CLASS_ESCAPES = 'dDwWsSpP';

    /**
     * The names of the POSIX classes RE2 knows, the same fourteen PCRE2 knows.
     */
    private const array POSIX_CLASS_NAMES = ['alnum', 'alpha', 'ascii', 'blank', 'cntrl', 'digit', 'graph', 'lower', 'print', 'punct', 'space', 'upper', 'word', 'xdigit'];

    /**
     * Why the gateway would refuse the constraint, or null when it reads it as Laravel does.
     */
    public static function refusal(string $expression): ?ConstraintRefusal
    {
        return self::scan($expression) ?? self::onlyAnchors($expression) ?? self::rewrittenEnd($expression) ?? self::compiles($expression);
    }

    /**
     * Whether an expression the gateway takes matches a value with a `/` in it. The gateway checks a
     * constraint against one segment of the path, so a parameter that takes a `/` in Laravel, as
     * with `.*`, is one the gateway can never reach.
     *
     * Every character a match consumes comes from an atom: a literal, an escape, a class, a `.` or
     * quoted text. The expression takes a `/` when one of its atoms matches it, read with the flags
     * of Laravel's router. An atom repeated `{0}` times counts as well, a form nobody needs.
     */
    public static function admitsSlash(string $expression): bool
    {
        foreach (self::atoms($expression) as $atom) {
            $admits = str_starts_with($atom, '\\Q')
                ? str_contains($atom, '/')
                : @preg_match("\x01^(?:".$atom.")$\x01sDu", '/') === 1;

            if ($admits) {
                return true;
            }
        }

        return false;
    }

    /**
     * The atoms of an expression the gateway takes, without the groups, alternatives, quantifiers
     * and anchors that arrange them.
     *
     * @return list<string>
     */
    private static function atoms(string $expression): array
    {
        $atoms = [];
        $length = strlen($expression);
        $at = 0;

        while ($at < $length) {
            $char = $expression[$at];
            $width = match ($char) {
                '\\' => self::escape($expression, $at, false)[1],
                '[' => self::characterClass($expression, $at)[1],
                '(' => self::group($expression, $at)[1],
                '{' => self::countedWidth($expression, $at),
                default => 1,
            };
            $width = is_int($width) && $width > 0 ? $width : 1;
            $token = substr($expression, $at, $width);
            $at += $width;

            if (! in_array($char, ['(', ')', '|', '*', '+', '?', '{', '^', '$'], true) && ! in_array($token, ['\\A', '\\z', '\\b', '\\B'], true)) {
                $atoms[] = $token;
            }
        }

        return $atoms;
    }

    /**
     * Walks the expression token by token and names the first construct the two engines do not
     * share.
     */
    private static function scan(string $expression): ?ConstraintRefusal
    {
        $length = strlen($expression);
        $afterQuantifier = false;
        $afterAssertion = false;
        $at = 0;

        while ($at < $length) {
            $char = $expression[$at];

            if (in_array($char, ['*', '+', '?', '{'], true)) {
                $width = $char === '{' ? self::countedWidth($expression, $at) : 1;

                if (! is_int($width)) {
                    return $width;
                }

                // A quantifier on a quantifier, such as a{2}{3}, which RE2 does not compile.
                if ($afterQuantifier) {
                    return ConstraintRefusal::Re2;
                }

                // A quantifier on an anchor, \b, \B or a group that only sets flags, such as \b*,
                // which RE2 repeats and PCRE2 refuses.
                if ($afterAssertion) {
                    return ConstraintRefusal::Reading;
                }

                $at += $width;

                // A possessive quantifier, such as a++, which RE2 does not compile. A lazy one, such
                // as a+?, both engines read alike.
                if (($expression[$at] ?? '') === '+') {
                    return ConstraintRefusal::Re2;
                }

                $at += ($expression[$at] ?? '') === '?' ? 1 : 0;
                $afterQuantifier = true;

                continue;
            }

            [$refusal, $width] = match ($char) {
                '\\' => self::escape($expression, $at, false),
                '[' => self::characterClass($expression, $at),
                '(' => self::group($expression, $at),
                default => [null, 1],
            };

            if ($refusal instanceof ConstraintRefusal) {
                return $refusal;
            }

            $token = substr($expression, $at, $width);

            if (self::isKeptAnchor($expression, $at, $token)) {
                return ConstraintRefusal::Reading;
            }

            // Empty quoted text. PCRE2 skips it, so a quantifier after it repeats what came before it,
            // while RE2 parses it as a step of its own that ends what came before: a{2}\Q\E+ is a
            // possessive a{2}+ in PCRE2 and (a{2})+ in RE2.
            if ($token === '\\Q\\E' || $token === '\\Q') {
                return ConstraintRefusal::Reading;
            }

            $at += $width;

            $afterQuantifier = false;
            $afterAssertion = self::isAssertion($token);
        }

        return null;
    }

    /**
     * Whether a token matches no character and PCRE2 refuses to repeat it: an anchor, `\b`, `\B`
     * or a group that only sets flags, such as `(?i)`.
     */
    private static function isAssertion(string $token): bool
    {
        return in_array($token, ['^', '$', '\\A', '\\z', '\\b', '\\B'], true)
            || (str_starts_with($token, '(') && str_ends_with($token, ')'));
    }

    /**
     * Whether Laravel's router keeps the anchor a token is. It strips one `^` or `\A` that opens
     * the constraint and one `$` or `\z` that closes it, the `\z` only when it is the first in the
     * constraint. PCRE2 reads an anchor the router keeps against the whole path and the gateway
     * against the segment, so `a|^b` matches `b` at the gateway and never in Laravel.
     */
    private static function isKeptAnchor(string $expression, int $at, string $token): bool
    {
        return match ($token) {
            '^', '\\A' => $at !== 0,
            '$' => $at !== strlen($expression) - 1,
            '\\z' => $at !== strlen($expression) - 2 || strpos($expression, '\\z') !== $at,
            default => false,
        };
    }

    /**
     * Laravel's router refuses a constraint once the anchors it strips leave nothing of it.
     */
    private static function onlyAnchors(string $expression): ?ConstraintRefusal
    {
        $rest = $expression;

        if (str_starts_with($rest, '^')) {
            $rest = substr($rest, 1);
        } elseif (str_starts_with($rest, '\\A')) {
            $rest = substr($rest, 2);
        }

        if (str_ends_with($rest, '$')) {
            $rest = substr($rest, 0, -1);
        } elseif (strpos($rest, '\\z') === strlen($rest) - 2) {
            $rest = substr($rest, 0, -2);
        }

        return $rest === '' ? ConstraintRefusal::Reading : null;
    }

    /**
     * How many bytes a counted quantifier at $at spans, or why the gateway refuses it.
     *
     * Both engines read `{n}`, `{n,}` and `{n,m}` as a quantifier when each count is digits without
     * a leading zero. Any other brace RE2 reads as text, while PCRE2 reads a count with a leading
     * zero as a quantifier too, and from 10.43 also `{,n}` and a quantifier with spaces. RE2 also
     * refuses a count above 1000.
     */
    private static function countedWidth(string $expression, int $at): int|ConstraintRefusal
    {
        if (preg_match('/\G\{(0|[1-9][0-9]*)(?:,(0|[1-9][0-9]*)?)?\}/', $expression, $count, 0, $at) !== 1) {
            return ConstraintRefusal::Reading;
        }

        if ((int) $count[1] > 1000 || (int) ($count[2] ?? 0) > 1000) {
            return ConstraintRefusal::Re2;
        }

        return strlen($count[0]);
    }

    /**
     * Why the gateway would refuse the escape that starts at $at, and how many bytes it spans.
     *
     * @return array{ConstraintRefusal|null, int}
     */
    private static function escape(string $expression, int $at, bool $inClass): array
    {
        $letter = $expression[$at + 1] ?? '';

        if ($letter === 'Q') {
            // RE2 knows no quoted text inside a class.
            return $inClass ? [ConstraintRefusal::Re2, 0] : self::quoted($expression, $at);
        }

        if ($letter >= '1' && $letter <= '9') {
            // RE2 reads a digit from 1 to 7 followed by an octal digit as an octal code, which PCRE2
            // reads as a backreference once there are that many groups. Every other digit after a
            // backslash RE2 does not compile: a digit alone, which is a backreference, an 8 or a 9,
            // and a digit from 1 to 7 followed by an 8 or a 9.
            $next = $expression[$at + 2] ?? '';

            return [$letter <= '7' && $next >= '0' && $next <= '7' ? ConstraintRefusal::Reading : ConstraintRefusal::Re2, 2];
        }

        if ($letter === '0') {
            // Both engines read up to two more octal digits after it as one code, such as `\057`
            // for a `/`.
            $width = 2;

            while ($width < 4 && preg_match('/\A[0-7]\z/', $expression[$at + $width] ?? '') === 1) {
                $width++;
            }

            return [null, $width];
        }

        if ($letter === 'v') {
            // A vertical tab in RE2, any vertical space in PCRE2.
            return [ConstraintRefusal::Reading, 2];
        }

        if ($letter === 'b' && $inClass) {
            // A backspace inside a class in PCRE2, which RE2 does not compile.
            return [ConstraintRefusal::Re2, 0];
        }

        if ($letter === 'x') {
            return self::hex($expression, $at);
        }

        if ($letter === 'p' || $letter === 'P') {
            return self::property($expression, $at);
        }

        if ($letter !== '' && str_contains(self::ESCAPES_RE2_REFUSES, $letter)) {
            return [ConstraintRefusal::Re2, 2];
        }

        return [null, 2];
    }

    /**
     * Quoted text from `\Q` up to `\E` or the end, which both engines read as text, braces and all.
     *
     * Laravel's router puts `?:` behind a `(` before PCRE2 sees the expression, and it does not know
     * quoted text from the rest, so a `(` there can change the text.
     *
     * @return array{ConstraintRefusal|null, int}
     */
    private static function quoted(string $expression, int $at): array
    {
        $end = strpos($expression, '\\E', $at + 2);
        $stop = $end === false ? strlen($expression) : $end;

        if (str_contains(substr($expression, $at + 2, $stop - $at - 2), '(')) {
            return [ConstraintRefusal::Reading, 0];
        }

        return [null, ($end === false ? $stop : $end + 2) - $at];
    }

    /**
     * A character by its code. RE2 takes `\x` with two hex digits or with hex digits in braces,
     * PCRE2 also with one digit or none.
     *
     * @return array{ConstraintRefusal|null, int}
     */
    private static function hex(string $expression, int $at): array
    {
        if (preg_match('/\G\\\\x(?:[0-9A-Fa-f]{2}|\{[0-9A-Fa-f]+\})/', $expression, $code, 0, $at) !== 1) {
            return [ConstraintRefusal::Re2, 0];
        }

        return [null, strlen($code[0])];
    }

    /**
     * A Unicode property: `\p` or `\P` with one letter, or with a name in braces that one `^` may
     * negate. The gateway refuses a name it does not know, see {@see PropertyName}.
     *
     * @return array{ConstraintRefusal|null, int}
     */
    private static function property(string $expression, int $at): array
    {
        $opening = $expression[$at + 2] ?? '';

        if ($opening !== '{') {
            return PropertyName::isKnown($opening) ? [null, 3] : [ConstraintRefusal::Re2, 0];
        }

        $end = strpos($expression, '}', $at + 3);
        $start = ($expression[$at + 3] ?? '') === '^' ? $at + 4 : $at + 3;

        if ($end === false || ! PropertyName::isKnown(substr($expression, $start, $end - $start))) {
            return [ConstraintRefusal::Re2, 0];
        }

        return [null, $end + 1 - $at];
    }

    /**
     * Why the gateway would refuse the character class that starts at $at, and how many bytes it
     * spans. A class that never closes is left to the compile check.
     *
     * The class is read item by item, as RE2 reads it: one character, which a `-` may join to the
     * next one as a range, a named class such as `[:alpha:]`, or an escape that stands for a class
     * of its own, such as `\d`. PCRE2 reads a `[` followed by `:`, `.` or `=` as POSIX syntax
     * wherever {@see self::posixSyntaxEnd()} finds its end, while RE2 reads a named class only where
     * an item starts, with a name {@see self::namedClassRe2Refuses()} checks, and knows no collating
     * element `[. .]` and no equivalence class `[= =]`. Where
     * RE2 reads text and PCRE2 POSIX syntax, PCRE2 refuses the construct: at the end of a range, and
     * as a collating element or an equivalence class. A `-` right after a named class or a class
     * escape is a member in RE2, and PCRE2 refuses it unless a `]` follows.
     *
     * @return array{ConstraintRefusal|null, int}
     */
    private static function characterClass(string $expression, int $at): array
    {
        $length = strlen($expression);
        $position = $at + 1;
        $position += ($expression[$position] ?? '') === '^' ? 1 : 0;

        // Whether the item just read is one character that a `-` may join to the next one, whether
        // the item read now ends such a range, and whether the item just read is a class of its own.
        $startsRange = false;
        $endsRange = false;
        $afterClass = false;

        // A `]` right after the opening is a member of the class, not its end.
        if (($expression[$position] ?? '') === ']') {
            $position++;
            $startsRange = true;
        }

        while ($position < $length && $expression[$position] !== ']') {
            $char = $expression[$position];

            if ($char === '\\') {
                [$refusal, $width] = self::escape($expression, $position, true);

                if ($refusal instanceof ConstraintRefusal) {
                    return [$refusal, 0];
                }

                $afterClass = str_contains(self::CLASS_ESCAPES, $expression[$position + 1] ?? '\\');
                $startsRange = ! $endsRange && ! $afterClass;
                $endsRange = false;
                $position += $width;

                continue;
            }

            $endsThisRange = $endsRange;
            $joinsNext = $startsRange;
            $followsClass = $afterClass;
            $startsRange = ! $endsThisRange;
            $endsRange = false;
            $afterClass = false;

            if ($char === '(') {
                // Laravel's router can put `?:` behind an unescaped `(`, and it does not know a class.
                return [ConstraintRefusal::Reading, 0];
            }

            if ($char === '[' && ! $endsThisRange && self::namedClassRe2Refuses($expression, $position)) {
                return [ConstraintRefusal::Re2, 0];
            }

            $posixEnd = $char === '[' ? self::posixSyntaxEnd($expression, $position + 1) : null;

            if ($posixEnd !== null) {
                if ($endsThisRange || $expression[$position + 1] !== ':') {
                    return [ConstraintRefusal::Reading, 0];
                }

                // A named class, which both engines read alike.
                $position = $posixEnd;
                $startsRange = false;
                $afterClass = true;

                continue;
            }

            if ($char === '-' && ($expression[$position + 1] ?? ']') !== ']') {
                if ($followsClass) {
                    return [ConstraintRefusal::Reading, 0];
                }

                if ($joinsNext) {
                    // After one character, a `-` that no `]` follows joins it to the next one.
                    $startsRange = false;
                    $endsRange = true;
                }
            }

            $position++;
        }

        return [null, $position + 1 - $at];
    }

    /**
     * Whether RE2 refuses the named class that the item of a class at $at opens. RE2 reads an item
     * that opens with `[:` as a named class up to the first `:]` after it, wherever that is, a `]`
     * before it included, and compiles only one of the names it knows, each also negated with a `^`.
     * Without a `:]` after it, the `[` is one character.
     */
    private static function namedClassRe2Refuses(string $expression, int $at): bool
    {
        $close = substr($expression, $at, 2) === '[:' ? strpos($expression, ':]', $at + 2) : false;

        if ($close === false) {
            return false;
        }

        $name = substr($expression, $at + 2, $close - $at - 2);

        return ! in_array(str_starts_with($name, '^') ? substr($name, 1) : $name, self::POSIX_CLASS_NAMES, true);
    }

    /**
     * Where the POSIX syntax that PCRE2 reads after a `[` in a class ends, or null where it reads
     * none, as `check_posix_syntax` in its compiler decides: the character at $at is `:`, `.` or `=`,
     * and the same character followed by a `]` comes before a `]` and before a `[` followed by that
     * character. A backslash before a `]` or before a backslash takes the next character with it.
     */
    private static function posixSyntaxEnd(string $expression, int $at): ?int
    {
        $terminator = $expression[$at] ?? '';

        if (! in_array($terminator, [':', '.', '='], true)) {
            return null;
        }

        $length = strlen($expression);

        for ($position = $at + 1; $position + 1 < $length; $position++) {
            $pair = substr($expression, $position, 2);

            if ($pair === '\\]' || $pair === '\\\\') {
                $position++;
            } elseif ($pair === '['.$terminator || $pair[0] === ']') {
                return null;
            } elseif ($pair === $terminator.']') {
                return $position + 2;
            }
        }

        return null;
    }

    /**
     * Why the gateway would refuse the group that starts at $at, and how many bytes its opening
     * spans.
     *
     * Both engines read a plain group, `(?:…)`, a named group as `(?<name>…)` or `(?P<name>…)`, and
     * the flags i, m, s and U, set or unset, where a `-` must be followed by a flag. Every other
     * kind is one RE2 does not compile: lookaround, an atomic group, a comment, a conditional,
     * recursion, a branch reset, a verb and any other flag.
     *
     * @return array{ConstraintRefusal|null, int}
     */
    private static function group(string $expression, int $at): array
    {
        $next = $expression[$at + 1] ?? '';

        if ($next !== '?' && $next !== '*') {
            return [null, 1];
        }

        if (preg_match('/\G\((?:\?:|\?P?<[A-Za-z_][A-Za-z0-9_]*>|\?[imsU]*(?:-[imsU]+)?[:)])/', $expression, $opening, 0, $at) === 1) {
            return [null, strlen($opening[0])];
        }

        return [ConstraintRefusal::Re2, 0];
    }

    /**
     * Laravel's router strips a `$` and a `\z` at the end of a constraint before it compiles it. An
     * escaped `$` at the end then loses the `$` it escaped, and an escaped backslash before a final
     * `z` loses the `z`.
     */
    private static function rewrittenEnd(string $expression): ?ConstraintRefusal
    {
        if (preg_match('/(\\\\*)([$z])\z/', $expression, $end) !== 1) {
            return null;
        }

        $backslashes = strlen($end[1]);
        $escapedDollar = $end[2] === '$' && $backslashes % 2 === 1;
        $escapedBackslashBeforeZ = $end[2] === 'z' && $backslashes > 0 && $backslashes % 2 === 0;

        return $escapedDollar || $escapedBackslashBeforeZ ? ConstraintRefusal::Reading : null;
    }

    /**
     * Whether PHP compiles the expression as Laravel's router does: anchored, with `s`, `D` and `u`.
     */
    private static function compiles(string $expression): ?ConstraintRefusal
    {
        return @preg_match('{^(?:'.$expression.')$}sDu', '') === false ? ConstraintRefusal::Invalid : null;
    }
}
