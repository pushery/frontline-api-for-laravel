<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Support;

use stdClass;

/**
 * JSON as the package writes it for the gateway.
 *
 * Slashes stay unescaped, which keeps a route pattern and standard base64 readable, and text stays
 * in UTF-8 rather than `\u` sequences. A value that cannot be encoded throws instead of turning
 * into `false`.
 *
 * @internal
 */
final class SheetJson
{
    /**
     * @param  array<array-key, mixed>|stdClass  $value
     */
    public static function encode(array|stdClass $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
