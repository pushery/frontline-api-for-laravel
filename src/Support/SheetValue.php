<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Support;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Pushery\FrontlineApi\Exceptions\InvalidSheetValue;
use SensitiveParameter;

/**
 * The checks a value passes before a rule sheet may carry it.
 *
 * Each pattern is the one the protocol's schema gives the field, anchored with `\A` and `\z`: a
 * `$` in PHP also matches before a final line feed, so a value with a trailing newline would pass
 * here and break the sheet at the gateway.
 *
 * @internal
 */
final class SheetValue
{
    /**
     * The largest integer that JSON, PHP and Go read alike.
     */
    public const int LARGEST_INTEGER = 9007199254740991;

    /**
     * The form of a tier name and of a limit class name.
     */
    private const string NAME = '/\A[a-z][a-z0-9_]{0,31}\z/';

    public static function matching(string $field, string $value, string $pattern, string $form): string
    {
        if (preg_match($pattern, $value) !== 1) {
            throw InvalidSheetValue::because($field, self::quoted($value).' is not '.$form);
        }

        return $value;
    }

    /**
     * Checked as matching() checks it, and refused without the value: a field a key may be stored in
     * by mistake keeps the key out of the message and out of the arguments of a stack trace.
     */
    public static function concealed(string $field, #[SensitiveParameter] string $value, string $pattern, string $form): string
    {
        if (preg_match($pattern, $value) !== 1) {
            throw InvalidSheetValue::because($field, 'the value given is not '.$form.' (not shown, as it may be the key itself)');
        }

        return $value;
    }

    /**
     * A tier name or a limit class name: a lower-case letter, then up to 31 of a-z, 0-9 and `_`.
     */
    public static function name(string $field, string $value): string
    {
        return self::matching($field, $value, self::NAME, 'a lower-case letter followed by up to 31 characters of a-z, 0-9 and "_"');
    }

    public static function between(string $field, int $value, int $least, int $most): int
    {
        if ($value < $least || $value > $most) {
            throw InvalidSheetValue::because($field, $value.' lies outside '.$least.' to '.$most);
        }

        return $value;
    }

    /**
     * The values as a list, each of them once.
     *
     * @param  array<array-key, string>  $values
     * @return list<string>
     */
    public static function distinct(string $field, array $values): array
    {
        $list = array_values($values);

        if (count(array_unique($list)) !== count($list)) {
            throw InvalidSheetValue::because($field, 'names a value twice');
        }

        return $list;
    }

    /**
     * A time as the protocol writes it: UTC, whole seconds and a `Z`.
     */
    public static function time(string $field, DateTimeInterface $time): string
    {
        $text = DateTimeImmutable::createFromInterface($time)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');

        // The year has four digits in the protocol; PHP writes a fifth one, or a minus sign, for
        // a year outside 0000 to 9999.
        if (preg_match('/\A[0-9]{4}-/', $text) !== 1) {
            throw InvalidSheetValue::because($field, $text.' lies outside the years 0000 to 9999');
        }

        return $text;
    }

    private static function quoted(string $value): string
    {
        return '"'.addcslashes($value, "\0..\37\"\\").'"';
    }
}
