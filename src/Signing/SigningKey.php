<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Signing;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * An Ed25519 key the package signs with, and the label the gateway knows its public half by.
 *
 * The secret half never leaves this object except into a signature: it is in no exception message
 * and in no dump of the object.
 *
 * @internal
 */
final readonly class SigningKey
{
    /**
     * The label of a key, as the envelope schema writes it: 1 to 63 lower-case letters, digits, dots
     * and hyphens, starting with a letter or digit.
     */
    public const string LABEL = '/\A[a-z0-9][a-z0-9.-]{0,62}\z/';

    /**
     * @param  non-empty-string  $secretKey  the secret Ed25519 key in the 64-byte form of libsodium
     */
    public function __construct(
        public string $keyId,
        #[SensitiveParameter] private string $secretKey,
    ) {
        if (preg_match(self::LABEL, $keyId) !== 1) {
            throw new InvalidArgumentException('A signing key is labeled with 1 to 63 lower-case letters, digits, dots and hyphens, starting with a letter or digit, not "'.$keyId.'".');
        }

        if (strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new InvalidArgumentException('The secret Ed25519 key "'.$keyId.'" is not '.SODIUM_CRYPTO_SIGN_SECRETKEYBYTES.' bytes long.');
        }

        // libsodium's secret key is the seed followed by the public key the seed gives. A key put
        // together from two keys signs what no public key the gateway knows verifies.
        if (! hash_equals(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair(substr($secretKey, 0, SODIUM_CRYPTO_SIGN_SEEDBYTES))), substr($secretKey, SODIUM_CRYPTO_SIGN_SEEDBYTES))) {
            throw new InvalidArgumentException('The secret Ed25519 key "'.$keyId.'" does not hold the public key its seed gives, so no gateway could verify what it signs.');
        }
    }

    /**
     * The key that grows from a 32-byte seed, as Ed25519 defines it.
     */
    public static function fromSeed(string $keyId, #[SensitiveParameter] string $seed): self
    {
        if (strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            throw new InvalidArgumentException('The seed of the Ed25519 key "'.$keyId.'" is not '.SODIUM_CRYPTO_SIGN_SEEDBYTES.' bytes long.');
        }

        return new self($keyId, sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed)));
    }

    /**
     * The public half, 32 raw bytes, which the gateway verifies with.
     *
     * @return non-empty-string
     */
    public function publicKey(): string
    {
        return sodium_crypto_sign_publickey_from_secretkey($this->secretKey);
    }

    /**
     * The detached Ed25519 signature of a message, 64 raw bytes.
     */
    public function sign(string $message): string
    {
        return sodium_crypto_sign_detached($message, $this->secretKey);
    }

    /**
     * What a dump of the key shows: its label, never its secret half.
     *
     * @return array{keyId: string}
     */
    public function __debugInfo(): array
    {
        return ['keyId' => $this->keyId];
    }
}
