<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Http;

use SensitiveParameter;

/**
 * The signature the gateway puts on every request it forwards, in the `Frontline-Signature` header.
 *
 * The gateway signs a canonical form of the request with HMAC-SHA-256, keyed with a material it
 * shares with Laravel, and sends the time of signing beside the MAC. During a change of material it
 * signs with the current and the previous one. The request body is not signed.
 *
 * @internal
 */
final class GatewaySignature
{
    /**
     * The header the gateway sends the signature in.
     */
    public const string HEADER = 'Frontline-Signature';

    /**
     * The first line of every canonical form, which keeps a signature of this scheme from matching
     * a text built for another purpose.
     */
    public const string CONTEXT = 'frontline-signature-v1';

    /**
     * How far apart the clocks of the gateway and Laravel may be, in seconds.
     */
    public const int SKEW_SECONDS = 5;

    /**
     * The longest header the check reads, in bytes.
     */
    public const int MAX_HEADER_BYTES = 512;

    /**
     * The text the gateway signs: the context, the time and the signed values, one per line, with
     * an empty line for a value the request does not carry and no line feed at the end.
     */
    public static function canonical(int $time, SignedRequest $request): string
    {
        return implode("\n", [
            self::CONTEXT,
            (string) $time,
            $request->requestId,
            $request->method,
            strtolower($request->host),
            $request->target,
            $request->keyId ?? '',
            $request->tenant ?? '',
            $request->route,
            $request->forwardedFor ?? '',
            $request->forwardedHost,
            $request->forwardedProto,
        ]);
    }

    /**
     * The header value the gateway sends: the time, then one MAC for the current material and,
     * during a change, one for the previous material.
     */
    public static function header(
        int $time,
        SignedRequest $request,
        #[SensitiveParameter] string $current,
        #[SensitiveParameter] ?string $previous = null,
    ): string {
        $text = self::canonical($time, $request);
        $header = 't='.$time.',v1='.self::mac($current, $text);

        if ($previous === null) {
            return $header;
        }

        return $header.',v1='.self::mac($previous, $text);
    }

    /**
     * The verdict on a request, reached in the order of the checks: the header is there, it keeps
     * the grammar and appears once, the time is neither ahead of the clock nor older than the
     * route's timeout allows, and one MAC matches an accepted material.
     *
     * @param  list<string>  $headers  every value of the `Frontline-Signature` header on the request
     * @param  list<string>  $accepted  the materials Laravel accepts
     */
    public static function verify(
        array $headers,
        SignedRequest $request,
        #[SensitiveParameter] array $accepted,
        int $now,
        int $routeTimeout,
    ): SignatureVerdict {
        if ($headers === []) {
            return SignatureVerdict::Missing;
        }

        $members = count($headers) === 1 ? self::members($headers[0]) : null;

        if ($members === null) {
            return SignatureVerdict::Malformed;
        }

        [$time, $macs] = $members;

        if ($time > $now + self::SKEW_SECONDS) {
            return SignatureVerdict::Future;
        }

        if ($now - $time > $routeTimeout + self::SKEW_SECONDS) {
            return SignatureVerdict::Expired;
        }

        $text = self::canonical($time, $request);

        foreach ($accepted as $material) {
            $expected = self::mac($material, $text);

            foreach ($macs as $given) {
                if (hash_equals($expected, $given)) {
                    return SignatureVerdict::Valid;
                }
            }
        }

        return SignatureVerdict::Mismatch;
    }

    /**
     * Whether a material is fit to share: at least 43 characters of the URL-safe base64 alphabet,
     * the length of 256 random bits.
     */
    public static function isUsableMaterial(#[SensitiveParameter] string $material): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]{43,}\z/', $material) === 1;
    }

    /**
     * The time and the MACs of a header value that keeps the grammar of the scheme, or null.
     *
     * Members are separated by commas without spaces, each a lower-case name, `=` and a value of
     * letters and digits. There is exactly one `t` of at most ten digits without a leading zero and
     * one or two `v1` of 64 lower-case hexadecimal digits. A member with another name, such as a
     * later scheme's, is ignored.
     *
     * @return array{int, list<string>}|null
     */
    private static function members(string $header): ?array
    {
        if (strlen($header) > self::MAX_HEADER_BYTES) {
            return null;
        }

        $times = [];
        $macs = [];

        foreach (explode(',', $header) as $member) {
            if (preg_match('/\A([a-z0-9]+)=([A-Za-z0-9]+)\z/', $member, $parts) !== 1) {
                return null;
            }

            if ($parts[1] === 't') {
                $times[] = $parts[2];
            } elseif ($parts[1] === 'v1') {
                $macs[] = $parts[2];
            }
        }

        if (count($times) !== 1 || preg_match('/\A[1-9][0-9]{0,9}\z/', $times[0]) !== 1) {
            return null;
        }

        $wellFormed = array_all($macs, static fn (string $mac): bool => preg_match('/\A[0-9a-f]{64}\z/', $mac) === 1);

        if ($macs === [] || count($macs) > 2 || ! $wellFormed) {
            return null;
        }

        return [(int) $times[0], $macs];
    }

    /**
     * The HMAC-SHA-256 of the text under the material, in lower-case hexadecimal.
     */
    private static function mac(#[SensitiveParameter] string $material, string $text): string
    {
        return hash_hmac('sha256', $text, $material);
    }
}
