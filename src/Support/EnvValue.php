<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Support;

/**
 * Reads a text setting from the environment the way the package's config file needs it.
 *
 * `env()` hands back a string for most values and never checks one against what the setting
 * allows. Each method here trims the value and then either takes it or falls back, so a typo in a
 * host's `.env` reaches the package as "not set" or as the shipped default, never as a setting.
 * The rule lives in the package rather than in the config file, because a host that published the
 * file keeps it as it was, while a fix here reaches every copy with the next update.
 */
final class EnvValue
{
    /**
     * A name of the given form, lower-cased, or null when the value is empty or has another form.
     *
     * @param  mixed  $value  what `env()` returned for the setting: a string, a boolean or null
     */
    public static function matching(mixed $value, string $pattern): ?string
    {
        $text = self::trimmed($value);

        if ($text === null) {
            return null;
        }

        $name = strtolower($text);

        return preg_match($pattern, $name) === 1 ? $name : null;
    }

    /**
     * One of the allowed values, lower-cased, or null for any other value.
     *
     * @param  mixed  $value  what `env()` returned for the setting: a string, a boolean or null
     * @param  list<string>  $allowed
     */
    public static function choice(mixed $value, array $allowed): ?string
    {
        $text = self::trimmed($value);
        $choice = $text === null ? null : strtolower($text);

        return in_array($choice, $allowed, true) ? $choice : null;
    }

    /**
     * The value as written, or the default when it is empty.
     *
     * @param  mixed  $value  what `env()` returned for the setting: a string, a boolean or null
     */
    public static function text(mixed $value, string $default): string
    {
        return self::trimmed($value) ?? $default;
    }

    /**
     * A secret as written, or null when it is empty. A secret has no default.
     *
     * @param  mixed  $value  what `env()` returned for the setting: a string, a boolean or null
     */
    public static function secret(mixed $value): ?string
    {
        return self::trimmed($value);
    }

    /**
     * The entries of a comma-separated list, each trimmed, or the default when no entry is left.
     *
     * @param  mixed  $value  what `env()` returned for the setting: a string, a boolean or null
     * @param  list<string>  $default
     * @return list<string>
     */
    public static function list(mixed $value, array $default): array
    {
        $entries = array_values(array_filter(
            array_map(trim(...), explode(',', self::trimmed($value) ?? '')),
            static fn (string $entry): bool => $entry !== '',
        ));

        return $entries === [] ? $default : $entries;
    }

    /**
     * The value trimmed, or null when it is no string or nothing is left of it. `env()` turns
     * `true` and `false` into booleans, `null` into null and `empty` into an empty string, and none
     * of them names a setting here.
     *
     * @param  mixed  $value  what `env()` returned for the setting: a string, a boolean or null
     */
    private static function trimmed(mixed $value): ?string
    {
        $text = is_string($value) ? trim($value) : '';

        return $text === '' ? null : $text;
    }
}
