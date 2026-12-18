<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Routing;

use Pushery\FrontlineApi\Exceptions\InvalidRouteDeclaration;
use Pushery\FrontlineApi\Support\SheetValue;

/**
 * The checks a value passes before a route declaration may carry it, each naming the route and the
 * field it belongs to when it fails.
 *
 * A layer and a config entry hold plain data, so every value is read here in the form the product
 * sheet writes it: a typo fails instead of passing as a default.
 *
 * @internal
 */
final class DeclaredValue
{
    /**
     * The most operations the gateway counts and limits apart on one route.
     */
    public const int MOST_OPERATIONS = 64;

    /**
     * The form of an operation's name, as the protocol writes it.
     */
    public const string OPERATION = '/\A[A-Za-z0-9][A-Za-z0-9._:\/-]{0,127}\z/';

    /**
     * The form of a limit class's name, as the protocol writes it.
     */
    public const string LIMIT_CLASS = '/\A[a-z][a-z0-9_]{0,31}\z/';

    /**
     * The form of an operation header's name in lower case, as the protocol writes it.
     */
    public const string OPERATION_HEADER = '/\A[a-z0-9][a-z0-9-]{0,63}\z/';

    /**
     * The form of an ability, as the protocol writes it.
     */
    public const string ABILITY = '/\A[a-z0-9][a-z0-9._:-]{0,63}\z/';

    /**
     * The form of what a guard limit counts by, the client address or a route parameter, as the
     * protocol writes it.
     */
    public const string GUARD_PER = '/\A(?:ip|parameter:[A-Za-z_][A-Za-z0-9_]{0,63})\z/';

    /**
     * The form of a media type without parameters, as the protocol writes it.
     */
    public const string MEDIA_TYPE = '/\A[a-z0-9][a-z0-9!#$&^_.+-]{0,126}\/[a-z0-9][a-z0-9!#$&^_.+-]{0,126}\z/';

    /**
     * @param  mixed  $value  the value as the layer or the config entry holds it, plain data of any form
     * @param  list<string>  $allowed
     */
    public static function oneOf(string $route, string $field, mixed $value, array $allowed): string
    {
        if (! is_string($value) || ! in_array($value, $allowed, true)) {
            throw InvalidRouteDeclaration::because($route, 'sets '.$field.' to '.self::shown($value).', where it takes '.implode(', ', $allowed));
        }

        return $value;
    }

    /**
     * @param  mixed  $value  the value as the layer or the config entry holds it, plain data of any form
     */
    public static function text(string $route, string $field, mixed $value, string $pattern, string $form): string
    {
        if (! is_string($value) || preg_match($pattern, $value) !== 1) {
            throw InvalidRouteDeclaration::because($route, 'sets '.$field.' to '.self::shown($value).', where it takes '.$form);
        }

        return $value;
    }

    /**
     * @param  mixed  $value  the value as the layer or the config entry holds it, plain data of any form
     */
    public static function integer(string $route, string $field, mixed $value, int $least, int $most): int
    {
        if (! is_int($value) || $value < $least || $value > $most) {
            throw InvalidRouteDeclaration::because($route, 'sets '.$field.' to '.self::shown($value).', where it takes a whole number from '.$least.' to '.$most);
        }

        return $value;
    }

    /**
     * @param  mixed  $value  the value as the layer or the config entry holds it, plain data of any form
     */
    public static function boolean(string $route, string $field, mixed $value): bool
    {
        if (! is_bool($value)) {
            throw InvalidRouteDeclaration::because($route, 'sets '.$field.' to '.self::shown($value).', where it takes true or false');
        }

        return $value;
    }

    /**
     * @param  mixed  $value  the value as the layer or the config entry holds it, plain data of any form
     * @return array{per: string, per_minute: int}
     */
    public static function guardLimit(string $route, mixed $value): array
    {
        if (! is_array($value) || array_keys($value) !== ['per', 'per_minute'] && array_keys($value) !== ['per_minute', 'per']) {
            throw InvalidRouteDeclaration::because($route, 'sets guard_limit to '.self::shown($value).', where it takes per and per_minute');
        }

        return [
            'per' => self::text($route, 'guard_limit.per', $value['per'], self::GUARD_PER, '"ip" or "parameter:" and a parameter name'),
            'per_minute' => self::integer($route, 'guard_limit.per_minute', $value['per_minute'], 1, SheetValue::LARGEST_INTEGER),
        ];
    }

    /**
     * @param  mixed  $value  the value as the layer or the config entry holds it, plain data of any form
     * @return array{request: list<string>, response: list<string>}
     */
    public static function mediaTypes(string $route, mixed $value): array
    {
        if (! is_array($value) || array_keys($value) !== ['request', 'response'] && array_keys($value) !== ['response', 'request']) {
            throw InvalidRouteDeclaration::because($route, 'sets media_types to '.self::shown($value).', where it takes a request and a response list');
        }

        $request = self::mediaTypeList($route, 'media_types.request', $value['request']);
        $response = self::mediaTypeList($route, 'media_types.response', $value['response']);

        if ($response === []) {
            throw InvalidRouteDeclaration::because($route, 'sets media_types.response to an empty list, where a route answers in at least one media type');
        }

        return ['request' => $request, 'response' => $response];
    }

    /**
     * The operations of a route as the product sheet lists them, from the map of operation names to
     * limit classes a declaration takes, in the order of the map.
     *
     * @param  mixed  $value  the value as the layer or the config entry holds it, plain data of any form
     * @return list<array{name: string, limit_class: string}>
     */
    public static function operations(string $route, mixed $value): array
    {
        if (! is_array($value) || $value === [] || array_is_list($value)) {
            throw InvalidRouteDeclaration::because($route, 'sets operations to '.self::shown($value).', where it takes a map of operation names to limit classes');
        }

        if (count($value) > self::MOST_OPERATIONS) {
            throw InvalidRouteDeclaration::because($route, 'declares '.count($value).' operations, where the gateway takes at most '.self::MOST_OPERATIONS);
        }

        $operations = [];

        foreach ($value as $name => $class) {
            $name = self::text($route, 'the name of an operation', (string) $name, self::OPERATION, 'a letter or a digit followed by up to 127 letters, digits and ".", "_", ":", "/" or "-"');

            if ($name === OperationHeader::OTHER) {
                throw InvalidRouteDeclaration::because($route, 'declares the operation "other", the name the gateway counts every undeclared operation under');
            }

            $operations[] = ['name' => $name, 'limit_class' => self::text($route, 'the limit class of the operation "'.$name.'"', $class, self::LIMIT_CLASS, 'a lower-case letter followed by up to 31 of a-z, 0-9 and "_"')];
        }

        return $operations;
    }

    /**
     * @param  mixed  $value  the value as the layer or the config entry holds it, plain data of any form
     * @return list<string>
     */
    private static function mediaTypeList(string $route, string $field, mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw InvalidRouteDeclaration::because($route, 'sets '.$field.' to '.self::shown($value).', where it takes a list of media types');
        }

        $types = [];

        foreach ($value as $type) {
            // A media type is case-insensitive, and the product sheet writes it in lower case.
            $types[] = self::text($route, $field, is_string($type) ? strtolower($type) : $type, self::MEDIA_TYPE, 'media types without parameters');
        }

        if (count(array_unique($types)) !== count($types)) {
            throw InvalidRouteDeclaration::because($route, 'names a media type twice in '.$field);
        }

        return $types;
    }

    /**
     * @param  mixed  $value  the value as the layer or the config entry holds it, plain data of any form
     */
    private static function shown(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => '"'.$value.'"',
            default => get_debug_type($value),
        };
    }
}
