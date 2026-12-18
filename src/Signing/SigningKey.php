<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Signing;

use InvalidArgumentException;
use SensitiveParameter;
use SensitiveParameterValue;

/**
 * An Ed25519 key the package signs with, and the label the gateway knows its public half by.
 *
 * The secret half never leaves this object except into a signature. No exception message names
 * it, and the object keeps it in a SensitiveParameterValue, whose value PHP hands to no dump and
 * refuses to serialize: var_dump, print_r, var_export and the VarDumper of Symfony behind the dump
 * and dd helpers show the label and never the secret half, and serializing the key throws.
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
     * The secret Ed25519 key in the 64-byte form of libsodium, in the wrapper no dump looks into.
     */
    private SensitiveParameterValue $secretKey;

    /**
     * @param  non-empty-string  $secretKey  the secret Ed25519 key in the 64-byte form of libsodium
     */
    public function __construct(
        #[SensitiveParameter] public string $keyId,
        #[SensitiveParameter] string $secretKey,
    ) {
        self::refuseUnlessLabel($keyId);

        if (strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new InvalidArgumentException('The secret Ed25519 key "'.$keyId.'" is not '.SODIUM_CRYPTO_SIGN_SECRETKEYBYTES.' bytes long.');
        }

        // libsodium's secret key is the seed followed by the public key the seed gives. A key put
        // together from two keys signs what no public key the gateway knows verifies.
        if (! hash_equals(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair(substr($secretKey, 0, SODIUM_CRYPTO_SIGN_SEEDBYTES))), substr($secretKey, SODIUM_CRYPTO_SIGN_SEEDBYTES))) {
            throw new InvalidArgumentException('The secret Ed25519 key "'.$keyId.'" does not hold the public key its seed gives, so no gateway could verify what it signs.');
        }

        $this->secretKey = new SensitiveParameterValue($secretKey);
    }

    /**
     * The key that grows from a 32-byte seed, as Ed25519 defines it.
     */
    public static function fromSeed(#[SensitiveParameter] string $keyId, #[SensitiveParameter] string $seed): self
    {
        self::refuseUnlessLabel($keyId);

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
        return sodium_crypto_sign_publickey_from_secretkey($this->secret());
    }

    /**
     * The detached Ed25519 signature of a message, 64 raw bytes.
     */
    public function sign(string $message): string
    {
        return sodium_crypto_sign_detached($message, $this->secret());
    }

    /**
     * What var_dump and print_r show of the key: its label.
     *
     * @return array{keyId: string}
     */
    public function __debugInfo(): array
    {
        return ['keyId' => $this->keyId];
    }

    /**
     * The secret key out of its wrapper. Only the constructor fills the wrapper, and only with a key
     * of 64 bytes it has checked.
     *
     * @return non-empty-string
     */
    private function secret(): string
    {
        /** @var non-empty-string $secretKey */
        $secretKey = $this->secretKey->getValue();

        return $secretKey;
    }

    /**
     * Refuses a label of another form without quoting it: the value given in its place may be the
     * key itself, and the message reaches the output of a command, a failed job and a log.
     */
    private static function refuseUnlessLabel(#[SensitiveParameter] string $keyId): void
    {
        if (preg_match(self::LABEL, $keyId) !== 1) {
            throw new InvalidArgumentException('A signing key is labeled with 1 to 63 lower-case letters, digits, dots and hyphens, starting with a letter or digit, and the label given is not of that form (not shown, as it may be the key itself).');
        }
    }
}
