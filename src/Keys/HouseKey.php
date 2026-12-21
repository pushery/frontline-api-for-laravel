<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Keys;

use Closure;
use Illuminate\Http\Request;
use Pushery\FrontlineApi\Exceptions\InvalidHouseKey;
use SensitiveParameter;

/**
 * A key in the house format the gateway reads, `frontline-key/1`:
 * `<product>_<environment>_[<tenant>_]<id>_<secret>` and a checksum of six characters.
 *
 * `issue()` gives a new key with a random identifier and secret, and `read()` takes a value apart by
 * the rules of the format, in their order, refusing it with the reason of the first rule it breaks.
 * The application shows a new key once and keeps its fingerprint, its identifier and its tenant,
 * never the key itself. The key sheet lists the key by the same fingerprint.
 */
final class HouseKey
{
    /**
     * The length of the longest key of the format, in bytes.
     */
    public const int MAX_LENGTH = 111;

    /**
     * The characters an identifier is drawn from.
     */
    private const string ID_CHARACTERS = 'abcdefghijklmnopqrstuvwxyz0123456789';

    /**
     * The characters a secret is drawn from.
     */
    private const string SECRET_CHARACTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

    /**
     * The digits of the checksum, base 62 in ASCII order.
     */
    private const string CHECKSUM_DIGITS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    /**
     * The callback that draws the identifier and the secret of the keys `issue()` gives, or null while
     * `random_int()` draws them.
     *
     * @var (Closure(string, string, string|null): array{string, string})|null
     */
    private static ?Closure $drawer = null;

    /**
     * @param  string  $value  the whole key, to be shown once and never stored
     * @param  string|null  $tenant  the tenant part, or null for a key without one
     * @param  string  $fingerprint  `sha256:` and the SHA-256 of the whole key in lower-case hex
     */
    private function __construct(
        public readonly string $value,
        public readonly string $product,
        public readonly string $environment,
        public readonly ?string $tenant,
        public readonly string $id,
        public readonly string $fingerprint,
    ) {}

    /**
     * A new key for the product and environment, and for the tenant unless it is null. Each character
     * of the identifier and of the secret is drawn uniformly from its alphabet with `random_int()`,
     * unless `drawUsing()` has handed the drawing to a callback. Whether the identifier is already
     * taken in its key sheet is for the caller to check where it stores the key, and to draw a new key
     * when it is.
     *
     * @throws InvalidHouseKey when a part of the key is not of the form the format allows
     */
    public static function issue(string $product, string $environment, ?string $tenant = null): self
    {
        $drawer = self::$drawer;

        if ($drawer instanceof Closure) {
            [$id, $secret] = $drawer($product, $environment, $tenant);

            return self::compose($product, $environment, $tenant, $id, $secret);
        }

        return self::compose($product, $environment, $tenant, self::draw(self::ID_CHARACTERS, 12), self::draw(self::SECRET_CHARACTERS, 43));
    }

    /**
     * Hand the drawing of the identifier and the secret of every key `issue()` gives to the callback,
     * until `drawNormally()` is called. The callback receives the product, the environment and the
     * tenant of the key and returns its identifier and its secret, and `issue()` composes the key from
     * them as `compose()` does, refusing a part the format does not allow. It is meant for a test that
     * needs to know the key the application issues, an identifier that is already taken included.
     *
     * @param  Closure(string, string, string|null): array{string, string}  $draw
     */
    public static function drawUsing(Closure $draw): void
    {
        self::$drawer = $draw;
    }

    /**
     * Draw the identifier and the secret of every key `issue()` gives with `random_int()` again.
     */
    public static function drawNormally(): void
    {
        self::$drawer = null;
    }

    /**
     * The key of the given parts with its checksum, for an identifier and a secret drawn elsewhere.
     *
     * @throws InvalidHouseKey when a part is not of the form the format allows
     */
    public static function compose(string $product, string $environment, ?string $tenant, string $id, #[SensitiveParameter] string $secret): self
    {
        $body = $product.'_'.$environment.'_'.($tenant === null ? '' : $tenant.'_').$id.'_'.$secret;

        return self::read($body.self::checksum($body));
    }

    /**
     * The key the value is, checked by the rules of the format in their order.
     *
     * @throws InvalidHouseKey with the reason of the first rule the value breaks
     */
    public static function read(#[SensitiveParameter] string $value): self
    {
        if (strlen($value) > self::MAX_LENGTH) {
            throw new InvalidHouseKey(HouseKeyRefusal::TooLong);
        }

        if (preg_match('/\A[A-Za-z0-9_]*\z/', $value) !== 1) {
            throw new InvalidHouseKey(HouseKeyRefusal::InvalidCharacter);
        }

        $parts = explode('_', $value);

        if (count($parts) === 5) {
            [$product, $environment, $tenant, $id, $last] = $parts;
        } elseif (count($parts) === 4) {
            [$product, $environment, $id, $last] = $parts;
            $tenant = null;
        } else {
            throw new InvalidHouseKey(HouseKeyRefusal::WrongPartCount);
        }

        $refusal = match (true) {
            preg_match('/\A[a-z]{2,10}\z/', $product) !== 1 => HouseKeyRefusal::InvalidProduct,
            $environment !== 'live' && $environment !== 'test' => HouseKeyRefusal::UnknownEnvironment,
            $tenant !== null && preg_match('/\A[a-z0-9]{1,32}\z/', $tenant) !== 1 => HouseKeyRefusal::InvalidTenant,
            preg_match('/\A[a-z0-9]{12}\z/', $id) !== 1 => HouseKeyRefusal::InvalidId,
            strlen($last) !== 49 => HouseKeyRefusal::InvalidSecret,
            self::checksum(substr($value, 0, -6)) !== substr($last, 43) => HouseKeyRefusal::ChecksumMismatch,
            default => null,
        };

        if ($refusal instanceof HouseKeyRefusal) {
            throw new InvalidHouseKey($refusal);
        }

        return new self($value, $product, $environment, $tenant, $id, self::fingerprintOf($value));
    }

    /**
     * The fingerprint a key sheet lists a key by: `sha256:` and the SHA-256 of the whole key in
     * lower-case hex.
     */
    public static function fingerprintOf(#[SensitiveParameter] string $value): string
    {
        return 'sha256:'.hash('sha256', $value);
    }

    /**
     * Whether the value is the key of the stored fingerprint, compared in constant time.
     */
    public static function matches(#[SensitiveParameter] string $value, string $fingerprint): bool
    {
        return hash_equals($fingerprint, self::fingerprintOf($value));
    }

    /**
     * The credential of the request as the gateway reads it: exactly one `Authorization` header with
     * the scheme `Bearer`, whatever its letter case, one space and a key of at least one character.
     * Anything else is null, the scheme and its space with nothing after them included. Laravel's
     * `bearerToken()` also takes `Basic x, Bearer <key>`, which the gateway refuses.
     */
    public static function bearerFrom(Request $request): ?string
    {
        $headers = $request->headers->all('authorization');

        if (count($headers) !== 1 || ! is_string($headers[0])) {
            return null;
        }

        return preg_match('/\ABearer (.+)\z/is', $headers[0], $match) === 1 ? $match[1] : null;
    }

    /**
     * The six checksum characters of a key's body: its CRC-32 (IEEE, as PHP's `crc32()` gives it on
     * a 64-bit build) in base 62, the most significant digit first.
     */
    public static function checksum(string $body): string
    {
        $number = crc32($body);
        $digits = '';

        for ($position = 0; $position < 6; $position++) {
            $digits = substr(self::CHECKSUM_DIGITS, $number % 62, 1).$digits;
            $number = intdiv($number, 62);
        }

        return $digits;
    }

    /**
     * The given number of characters, each drawn uniformly from the alphabet.
     */
    private static function draw(string $alphabet, int $length): string
    {
        $characters = '';

        for ($position = 0; $position < $length; $position++) {
            $characters .= substr($alphabet, random_int(0, strlen($alphabet) - 1), 1);
        }

        return $characters;
    }
}
