<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Sheets;

use Pushery\FrontlineApi\Exceptions\InvalidSheetValue;
use Pushery\FrontlineApi\Exceptions\SheetTooLarge;
use Pushery\FrontlineApi\Keys\Key;
use Pushery\FrontlineApi\Keys\KeyScope;
use Pushery\FrontlineApi\Signing\Envelope;
use Pushery\FrontlineApi\Signing\PayloadType;
use Pushery\FrontlineApi\Signing\SigningKey;
use Pushery\FrontlineApi\Support\Protocol;
use Pushery\FrontlineApi\Support\SheetJson;

/**
 * The bytes of a key sheet: the keys of one scope as fingerprints.
 *
 * The keys are written one at a time as the source yields them, so a scope with a million keys
 * exists only as the bytes of its sheet, never as a million arrays at once. Writing them is not
 * publishing them: a gateway loads a key sheet of at most 100,000 keys, and the job that publishes
 * one holds it to that bound.
 *
 * @internal
 */
final class KeySheet
{
    /**
     * The most keys a key sheet lists, the `maxItems` of `keys` in `key-sheet.schema.json`. A
     * gateway refuses a larger sheet with the reason `too_large` and keeps the one in effect.
     */
    public const int LARGEST_KEY_COUNT = 100000;

    /**
     * The most keys a gateway reloads in under a second while it serves requests. A larger sheet
     * slows the requests each reload meets.
     */
    public const int KEYS_RELOADED_UNDER_A_SECOND = 20000;

    /**
     * The bytes of the envelope a key list makes under the header, counted without building the
     * payload or signing it.
     */
    public static function envelopeBytes(SheetHeader $header, KeyScope $scope, string $keyList, SigningKey $key, ?SigningKey $next = null): int
    {
        // assemble() puts the key list into the payload as it is.
        return Envelope::length(PayloadType::KeySheet, strlen(self::assemble($header, $scope, '')) + strlen($keyList), $key, $next);
    }

    /**
     * Refuses an envelope of more bytes than a gateway loads.
     *
     * @throws SheetTooLarge
     */
    public static function refuseEnvelope(KeyScope $scope, int $bytes): void
    {
        if (! Envelope::fits($bytes)) {
            throw SheetTooLarge::envelope($scope, $bytes);
        }
    }

    /**
     * What makes the key sheet of a scope smaller. The product's sheet loses the keys no longer
     * used and stops growing once new keys carry a tenant part; the keys it holds stay in it,
     * since a gateway looks a key up only in the sheet of its tenant part. A tenant's sheet loses
     * the keys the tenant no longer uses.
     */
    public static function howToShrink(KeyScope $scope): string
    {
        return match ($scope->tenant) {
            null => 'Revoke the keys no longer used, and issue new keys with a tenant part, which the key source keeps in the scope of that part. A key without a tenant part stays in this sheet: a gateway looks a key up only in the sheet of its tenant part.',
            default => 'Revoke the keys the tenant "'.$scope->tenant.'" no longer uses.',
        };
    }

    /**
     * The payload of the key sheet of a scope, with the keys in the order the source yields them.
     *
     * @param  iterable<Key>  $keys
     */
    public static function payload(SheetHeader $header, KeyScope $scope, iterable $keys): string
    {
        return self::assemble($header, $scope, self::keyList($scope, $keys));
    }

    /**
     * The `keys` member of the key sheet of a scope as JSON, with the keys in the order the source
     * yields them: the part of the sheet that changes with its keys, whatever its header says.
     *
     * The gateway refuses a key sheet as a whole when two keys share an identifier, or when a key
     * of a tenant's sheet acts for another tenant; both are refused here before any byte leaves.
     *
     * @param  iterable<Key>  $keys
     */
    public static function keyList(KeyScope $scope, iterable $keys): string
    {
        $list = '[';
        $seen = [];
        $separator = '';

        foreach ($keys as $key) {
            if (isset($seen[$key->id])) {
                throw InvalidSheetValue::because('key sheet', 'it names the key "'.$key->id.'" twice');
            }

            if ($scope->tenant !== null && $key->tenant !== $scope->tenant) {
                throw InvalidSheetValue::because('key sheet', 'the key "'.$key->id.'" acts for another tenant than the sheet of "'.$scope->tenant.'"');
            }

            $seen[$key->id] = true;
            $list .= $separator.SheetJson::encode($key->toSheet());
            $separator = ',';
        }

        return $list.']';
    }

    /**
     * The payload of the key sheet of a scope around a key list keyList() wrote.
     */
    public static function assemble(SheetHeader $header, KeyScope $scope, string $keyList): string
    {
        $members = $scope->toSheet();

        return substr(SheetJson::encode([
            'protocol' => Protocol::VERSION,
            'kind' => 'key_sheet',
            'product' => $header->product,
            'environment' => $header->environment,
            'scope' => $members['scope'],
            'tenant' => $members['tenant'],
            'sequence' => $header->sequence,
            'issued_at' => $header->issuedAt,
            'expires_at' => $header->expiresAt,
        ]), 0, -1).',"keys":'.$keyList.'}';
    }
}
