<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Signing;

use Illuminate\Contracts\Config\Repository;
use RuntimeException;

/**
 * The keys the configuration names for signing: the current one, and during a change the next one,
 * which signs beside it.
 *
 * A key is the base64 of the 64-byte Ed25519 secret key of libsodium, labeled by its key id. A
 * message about a key names its setting and its environment variable, at most its label, and never
 * its value.
 *
 * @internal
 */
final class SigningKeys
{
    /**
     * @return array{SigningKey, SigningKey|null}
     */
    public static function fromConfig(Repository $config): array
    {
        $current = self::key($config, 'key', 'FRONTLINE_API_SIGNING_KEY');

        if (! $current instanceof SigningKey) {
            throw new RuntimeException('No signing key is set: frontline-api.signing.key (FRONTLINE_API_SIGNING_KEY) and frontline-api.signing.key_id (FRONTLINE_API_SIGNING_KEY_ID) name the key every sheet is signed with.');
        }

        $next = self::key($config, 'next_key', 'FRONTLINE_API_SIGNING_NEXT_KEY');

        // The gateway reads an envelope that carries two signatures under one label as malformed,
        // whatever the signatures say, so the next key of a change needs a label of its own.
        if ($next instanceof SigningKey && $next->keyId === $current->keyId) {
            throw new RuntimeException('frontline-api.signing.next_key_id (FRONTLINE_API_SIGNING_NEXT_KEY_ID) names "'.$next->keyId.'", the label of the current key in frontline-api.signing.key_id (FRONTLINE_API_SIGNING_KEY_ID), and the gateway refuses every envelope that carries two signatures under one label. Give the next key a label of its own.');
        }

        return [$current, $next];
    }

    private static function key(Repository $config, string $setting, string $variable): ?SigningKey
    {
        $encoded = $config->get('frontline-api.signing.'.$setting);

        if (! is_string($encoded) || $encoded === '') {
            return null;
        }

        $label = $config->get('frontline-api.signing.'.$setting.'_id');
        $secret = base64_decode($encoded, true);

        // A label of another form is refused like a missing one, and so without being quoted: a
        // hand-written configuration may name the key itself in its place. The shipped one reads the
        // variable through the same pattern and hands no such value on.
        if (! is_string($label) || preg_match(SigningKey::LABEL, $label) !== 1 || $secret === false || $secret === '') {
            throw new RuntimeException('frontline-api.signing.'.$setting.' ('.$variable.') is not the base64 of an Ed25519 secret key labeled in frontline-api.signing.'.$setting.'_id ('.$variable.'_ID).');
        }

        return new SigningKey($label, $secret);
    }
}
