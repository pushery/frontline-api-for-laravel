<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Signing;

/**
 * One signature of an envelope: the label of the key that made it and the signature in standard
 * base64.
 *
 * @internal
 */
final readonly class EnvelopeSignature
{
    public function __construct(
        public string $keyId,
        public string $sig,
    ) {}
}
