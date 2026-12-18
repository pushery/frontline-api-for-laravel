<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Sheets;

use Pushery\FrontlineApi\Exceptions\InvalidSheetValue;
use Pushery\FrontlineApi\Support\Protocol;
use Pushery\FrontlineApi\Support\SheetJson;
use stdClass;

/**
 * The bytes of a product sheet: what applies to the whole product, the backend's limits, the tiers
 * and the routes.
 *
 * @internal
 */
final class ProductSheet
{
    /**
     * The members a product sheet carries after the ones every sheet opens with, in their order.
     */
    private const array BODY = ['backend', 'tiers', 'routes'];

    /**
     * The payload of a product sheet with the given body.
     *
     * The body holds `backend`, `tiers` and `routes` and nothing else, as objects where the protocol
     * writes objects: JSON decoded without the associative flag keeps an empty object `{}`, where
     * an empty PHP array would be written `[]` and make the sheet invalid.
     */
    public static function payload(SheetHeader $header, stdClass $body): string
    {
        $members = get_object_vars($body);
        $names = array_keys($members);

        if (array_diff($names, self::BODY) !== [] || array_diff(self::BODY, $names) !== []) {
            throw InvalidSheetValue::because('product sheet', 'its body holds '.($names === [] ? 'nothing' : implode(', ', $names)).', where it holds exactly '.implode(', ', self::BODY));
        }

        return SheetJson::encode([
            'protocol' => Protocol::VERSION,
            'kind' => 'product_sheet',
            'product' => $header->product,
            'environment' => $header->environment,
            'sequence' => $header->sequence,
            'issued_at' => $header->issuedAt,
            'expires_at' => $header->expiresAt,
            'backend' => $members['backend'],
            'tiers' => $members['tiers'],
            'routes' => $members['routes'],
        ]);
    }
}
