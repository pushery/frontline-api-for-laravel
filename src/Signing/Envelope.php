<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Signing;

use Pushery\FrontlineApi\Support\SheetJson;

/**
 * A message for the gateway in a DSSE envelope: its media type, its bytes in standard base64, and
 * one or two Ed25519 signatures over the pre-authentication encoding of type and bytes.
 *
 * The signature covers the exact bytes the envelope carries, so a message is serialized once,
 * signed, and stored as it was signed.
 *
 * @internal
 */
final readonly class Envelope
{
    /**
     * The most bytes an envelope holds, of a product sheet, a key sheet and the heartbeat alike. A
     * gateway refuses a larger one by its bytes, before it opens it, and keeps the sheet it holds.
     */
    public const int LARGEST_BYTES = 40000000;

    /**
     * The most signatures an envelope carries: while the signing key changes, the current key and the
     * next one both sign.
     */
    private const int MAX_SIGNATURES = 2;

    /**
     * @param  list<EnvelopeSignature>  $signatures
     */
    public function __construct(
        public string $payloadType,
        public string $payload,
        public array $signatures,
    ) {}

    /**
     * The bytes a signature covers: the media type and the payload, each preceded by its length, so
     * that no pair of type and payload encodes the same as another.
     */
    public static function preAuthenticationEncoding(string $payloadType, string $body): string
    {
        return 'DSSEv1 '.strlen($payloadType).' '.$payloadType.' '.strlen($body).' '.$body;
    }

    /**
     * The envelope of a payload signed with the current key and, while the gateway learns the next
     * one, with the next key as well, the current one first.
     */
    public static function sign(PayloadType $type, string $body, SigningKey $key, ?SigningKey $next = null): self
    {
        $message = self::preAuthenticationEncoding($type->value, $body);
        $signatures = [new EnvelopeSignature($key->keyId, base64_encode($key->sign($message)))];

        if ($next instanceof SigningKey) {
            $signatures[] = new EnvelopeSignature($next->keyId, base64_encode($next->sign($message)));
        }

        return new self($type->value, base64_encode($body), $signatures);
    }

    /**
     * Whether a gateway loads an envelope of the given bytes.
     */
    public static function fits(int $bytes): bool
    {
        return $bytes <= self::LARGEST_BYTES;
    }

    /**
     * The bytes toJson() writes for a payload of the given length, signed with the current key and,
     * where given, the next one: the payload takes four characters of base64 for every three bytes
     * or part of them, every signature the same number of characters, and nothing is escaped.
     */
    public static function length(PayloadType $type, int $payloadBytes, SigningKey $key, ?SigningKey $next = null): int
    {
        $signature = base64_encode(str_repeat("\0", SODIUM_CRYPTO_SIGN_BYTES));
        $signatures = [new EnvelopeSignature($key->keyId, $signature)];

        if ($next instanceof SigningKey) {
            $signatures[] = new EnvelopeSignature($next->keyId, $signature);
        }

        return strlen(new self($type->value, '', $signatures)->toJson()) + 4 * intdiv($payloadBytes + 2, 3);
    }

    /**
     * The verdict the gateway reaches over this envelope with the public keys it knows by label.
     *
     * The gateway reads the form of the whole envelope before it looks for a key, and an envelope
     * that breaks it is malformed whatever its signatures say: one of the protocol's media types, a
     * payload that is not empty, one or two signatures, and each of them under a label of its own
     * that fits the pattern, 64 bytes in canonical standard base64, whether the gateway knows that
     * label or not.
     *
     * @param  array<string, non-empty-string>  $publicKeys  raw 32-byte Ed25519 public keys by their labels
     */
    public function verify(array $publicKeys): EnvelopeVerdict
    {
        $body = $this->decoded($this->payload);
        $signatures = $this->signatureBytes();

        if (PayloadType::tryFrom($this->payloadType) === null || $body === null || $body === '' || $signatures === null) {
            return EnvelopeVerdict::Malformed;
        }

        $message = self::preAuthenticationEncoding($this->payloadType, $body);
        $known = false;

        foreach ($signatures as [$label, $sig]) {
            $publicKey = $publicKeys[$label] ?? null;

            if ($publicKey === null) {
                continue;
            }

            $known = true;

            if (sodium_crypto_sign_verify_detached($sig, $message, $publicKey)) {
                return EnvelopeVerdict::Valid;
            }
        }

        return $known ? EnvelopeVerdict::Mismatch : EnvelopeVerdict::UnknownKey;
    }

    /**
     * The envelope as its JSON object holds it, with the field names of DSSE.
     *
     * @return array{payloadType: string, payload: string, signatures: list<array{keyid: string, sig: string}>}
     */
    public function toArray(): array
    {
        return [
            'payloadType' => $this->payloadType,
            'payload' => $this->payload,
            'signatures' => array_map(
                static fn (EnvelopeSignature $signature): array => ['keyid' => $signature->keyId, 'sig' => $signature->sig],
                $this->signatures,
            ),
        ];
    }

    /**
     * The envelope as the store and the copies hold it: its JSON object, with slashes of the base64
     * left unescaped.
     */
    public function toJson(): string
    {
        return SheetJson::encode($this->toArray());
    }

    /**
     * Every signature as its label and its 64 bytes, or null when the envelope carries none or more
     * than two, when a label breaks the pattern or repeats, or when a signature is not 64 bytes in
     * canonical standard base64.
     *
     * @return list<array{string, non-empty-string}>|null
     */
    private function signatureBytes(): ?array
    {
        if ($this->signatures === [] || count($this->signatures) > self::MAX_SIGNATURES) {
            return null;
        }

        $labels = [];
        $signatures = [];

        foreach ($this->signatures as $signature) {
            $sig = $this->decoded($signature->sig);

            if (isset($labels[$signature->keyId]) || preg_match(SigningKey::LABEL, $signature->keyId) !== 1 || $sig === null || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
                return null;
            }

            $labels[$signature->keyId] = true;
            $signatures[] = [$signature->keyId, $sig];
        }

        return $signatures;
    }

    /**
     * The bytes of standard base64 in its one canonical spelling, with padding and with zero padding
     * bits, or null for any other spelling.
     */
    private function decoded(string $base64): ?string
    {
        $decoded = base64_decode($base64, true);

        if ($decoded === false || base64_encode($decoded) !== $base64) {
            return null;
        }

        return $decoded;
    }
}
