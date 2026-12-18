<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Keys;

use Pushery\FrontlineApi\Exceptions\InvalidSheetValue;
use Pushery\FrontlineApi\Support\SheetValue;

/**
 * The fixed rules of a key: where it may be used from, and on which routes.
 *
 * Each rule is either null, which leaves the key unrestricted there, or a list of at least one
 * value. An empty list would forbid everything and is refused; a key that may be used nowhere is
 * revoked instead.
 */
final readonly class KeyRules
{
    /**
     * A dotted IPv4 address whose parts carry no leading zero, which the gateway refuses.
     */
    private const string IPV4 = '/\A(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])(?:\.(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])){3}\z/';

    /**
     * The form of a route name a key is limited to, as the key sheet writes it.
     */
    private const string ROUTE = '/\A[a-z0-9][a-z0-9._-]{0,127}\z/';

    /**
     * The address ranges the key may be used from, or null for any address.
     *
     * @var list<string>|null
     */
    public ?array $cidrs;

    /**
     * The route names the key may be used on, or null for every route its abilities allow.
     *
     * @var list<string>|null
     */
    public ?array $routes;

    /**
     * @param  array<array-key, string>|null  $cidrs  address ranges such as `203.0.113.0/24` or `2001:db8::/32`
     * @param  array<array-key, string>|null  $routes  route names such as `api.links.index`
     *
     * @throws InvalidSheetValue when a rule is an empty list, names a value twice, or holds an address range or a route name of another form
     */
    public function __construct(?array $cidrs = null, ?array $routes = null)
    {
        $this->cidrs = $cidrs === null ? null : array_map($this->range(...), $this->restriction('key rules.cidrs', $cidrs));
        $this->routes = $routes === null ? null : array_map($this->route(...), $this->restriction('key rules.routes', $routes));
    }

    /**
     * Rules that restrict the key neither by address nor by route.
     */
    public static function none(): self
    {
        return new self;
    }

    /**
     * The rules as a key sheet writes them.
     *
     * @return array{cidrs: list<string>|null, routes: list<string>|null}
     */
    public function toSheet(): array
    {
        return ['cidrs' => $this->cidrs, 'routes' => $this->routes];
    }

    /**
     * @param  array<array-key, string>  $values
     * @return list<string>
     */
    private function restriction(string $field, array $values): array
    {
        $list = SheetValue::distinct($field, $values);

        if ($list === []) {
            throw InvalidSheetValue::because($field, 'is an empty list; null leaves the key unrestricted');
        }

        return $list;
    }

    private function range(string $range): string
    {
        if (preg_match('#\A([0-9A-Fa-f:.]{2,39})/(0|[1-9][0-9]{0,2})\z#', $range, $parts) !== 1 || ! $this->isPrefix($parts[1], (int) $parts[2])) {
            throw InvalidSheetValue::because('key rules.cidrs', '"'.$range.'" is not an address range such as 203.0.113.0/24 or 2001:db8::/32');
        }

        return $range;
    }

    /**
     * Whether an address and a prefix length form a range the gateway can parse.
     */
    private function isPrefix(string $address, int $bits): bool
    {
        if (! str_contains($address, ':')) {
            return preg_match(self::IPV4, $address) === 1 && $bits <= 32;
        }

        // An IPv6 address may end in a dotted IPv4 address, held to the same strict form.
        $tail = substr($address, (int) strrpos($address, ':') + 1);

        return inet_pton($address) !== false
            && (! str_contains($tail, '.') || preg_match(self::IPV4, $tail) === 1)
            && $bits <= 128;
    }

    private function route(string $route): string
    {
        return SheetValue::matching('key rules.routes', $route, self::ROUTE, 'a route name of up to 128 characters of a-z, 0-9, ".", "_" and "-" that starts with a letter or a digit');
    }
}
