<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Http;

use InvalidArgumentException;

/**
 * Laravel's permission for the gateway to keep a response, as the `Frontline-Cache` header carries
 * it: for how many seconds the response is the same for every caller of the tenant, for how many
 * more the gateway may still answer with it while Laravel fails, and which request headers the
 * response depends on.
 *
 * The header is a dictionary in the canonical serialization of RFC 9651. A gateway that keeps
 * responses reads that spelling and no other, so any other spelling grants nothing.
 */
final readonly class CachePermission
{
    public const string HEADER = 'Frontline-Cache';

    /**
     * The longest time a permission grants, in seconds: one day.
     */
    public const int LONGEST = 86400;

    /**
     * The members of the dictionary, in the order they are written.
     */
    private const array MEMBERS = ['max-age', 'stale-if-error', 'vary'];

    /**
     * The request headers the response depends on, in lower case and ascending order.
     *
     * @var list<string>
     */
    public array $vary;

    /**
     * @param  list<string>  $vary  names of the request headers the response depends on, in upper or lower case and in any order
     */
    public function __construct(
        public int $maxAge,
        public ?int $staleIfError = null,
        array $vary = [],
    ) {
        if ($maxAge < 1 || $maxAge > self::LONGEST) {
            throw new InvalidArgumentException('A cache permission lasts from 1 to '.self::LONGEST.' seconds, not '.$maxAge.'.');
        }

        if ($staleIfError !== null && ($staleIfError < 0 || $staleIfError > self::LONGEST)) {
            throw new InvalidArgumentException('A cache permission outlasts a failure by 0 to '.self::LONGEST.' seconds, not '.$staleIfError.'.');
        }

        $names = [];

        foreach ($vary as $name) {
            if (preg_match('/\A[A-Za-z0-9-]+\z/', $name) !== 1) {
                throw new InvalidArgumentException('A cache permission names the request headers it depends on, and "'.$name.'" is no header name.');
            }

            $names[] = strtolower($name);
        }

        $names = array_unique($names);
        sort($names, SORT_STRING);
        $this->vary = $names;
    }

    /**
     * The permission a header value grants, or why it grants none. Only the canonical serialization
     * grants one, the same spelling `toHeader()` writes.
     */
    public static function fromHeader(string $value): self|CacheRefusal
    {
        if ($value === '') {
            return CacheRefusal::MissingMaxAge;
        }

        $maxAge = null;
        $staleIfError = null;
        $vary = [];
        $next = 0;

        foreach (explode(', ', $value) as $member) {
            $pair = explode('=', $member, 2);
            $at = array_search($pair[0], self::MEMBERS, true);

            if (! isset($pair[1]) || $at === false) {
                return CacheRefusal::UnknownMember;
            }

            if ($at < $next) {
                return CacheRefusal::NotCanonical;
            }

            $next = $at + 1;

            if ($pair[0] === 'vary') {
                $vary = self::names($pair[1]);

                if ($vary === null) {
                    return CacheRefusal::BadVary;
                }

                continue;
            }

            $seconds = self::seconds($pair[1], $pair[0] === 'max-age' ? 1 : 0);

            if ($seconds instanceof CacheRefusal) {
                return $seconds;
            }

            if ($pair[0] === 'max-age') {
                $maxAge = $seconds;
            } else {
                $staleIfError = $seconds;
            }
        }

        if ($maxAge === null) {
            return CacheRefusal::MissingMaxAge;
        }

        return new self($maxAge, $staleIfError, $vary);
    }

    /**
     * The permission a response grants with the values of its `Frontline-Cache` field lines, in their
     * order, or why it grants none. One line is read as its value, and no line as an empty value.
     * More lines grant nothing, even when each is valid and all are the same: a recipient that joins
     * them reads a value the canonical serialization refuses, and one that reads only the first line
     * takes a part of what the response sent for all of it.
     *
     * @param  list<string>  $lines  the value of each line that sets the header, in their order
     */
    public static function fromHeaderLines(array $lines): self|CacheRefusal
    {
        if (count($lines) > 1) {
            return CacheRefusal::RepeatedHeader;
        }

        return self::fromHeader($lines[0] ?? '');
    }

    /**
     * The header value in the canonical serialization: the members in their order, separated by a
     * comma and a space, and the request headers as strings in an inner list.
     */
    public function toHeader(): string
    {
        $members = ['max-age='.$this->maxAge];

        if ($this->staleIfError !== null) {
            $members[] = 'stale-if-error='.$this->staleIfError;
        }

        if ($this->vary !== []) {
            $members[] = 'vary=("'.implode('" "', $this->vary).'")';
        }

        return implode(', ', $members);
    }

    /**
     * A canonical integer from the lowest value to one day, or why it is none.
     */
    private static function seconds(string $raw, int $lowest): int|CacheRefusal
    {
        if (preg_match('/\A(?:0|[1-9][0-9]{0,14})\z/', $raw) !== 1) {
            return CacheRefusal::NotCanonical;
        }

        $seconds = (int) $raw;

        if ($seconds < $lowest || $seconds > self::LONGEST) {
            return CacheRefusal::OutOfRange;
        }

        return $seconds;
    }

    /**
     * The request headers of an inner list of lower-case names as strings in strictly ascending
     * order, so that one set of names has one spelling, or null.
     *
     * @return list<string>|null
     */
    private static function names(string $raw): ?array
    {
        if (! str_starts_with($raw, '(') || ! str_ends_with($raw, ')')) {
            return null;
        }

        $names = [];
        $last = '';

        foreach (explode(' ', substr($raw, 1, -1)) as $item) {
            if (preg_match('/\A"([a-z0-9-]+)"\z/', $item, $name) !== 1 || strcmp($name[1], $last) <= 0) {
                return null;
            }

            $names[] = $name[1];
            $last = $name[1];
        }

        return $names;
    }
}
