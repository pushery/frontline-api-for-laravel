<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Status;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use Pushery\FrontlineApi\Support\Protocol;

/**
 * What a gateway last reported about itself: its version, the protocol versions it reads and its
 * mode, the sequences of the product sheet and of the heartbeat it holds, how many key sheets it
 * holds, and the digest over the sheets it counts, without one that has expired, which the gateway
 * computes the way the heartbeat does.
 *
 * @internal
 */
final readonly class GatewayReport
{
    /**
     * The modes a gateway reports, as the schema of a report allows them.
     */
    public const array MODES = ['observe', 'enforce'];

    /**
     * The members every report carries, as the schema of a report requires them. `product_sheet`,
     * `heartbeat` and `sheets_digest` are null while a gateway holds no such sheet, and present all
     * the same.
     */
    public const array MEMBERS = ['protocol', 'kind', 'product', 'environment', 'gateway', 'version', 'protocols', 'mode', 'reported_at', 'product_sheet', 'key_sheets', 'heartbeat', 'sheets_digest'];

    /**
     * The form of the version a gateway reports, as the schema writes it between its anchors: `dev`,
     * or a release without the `v` of its tag.
     */
    public const string VERSION = '(?:dev|[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,4}(?:-[0-9A-Za-z.-]{1,32})?)';

    /**
     * The form of the digest a gateway reports over the sheets it counts, as the schema writes it
     * between its anchors.
     */
    public const string DIGEST = 'sha256:[0-9a-f]{64}';

    /**
     * @param  list<int>  $protocols
     * @param  int|null  $heartbeat  the sequence of the heartbeat the gateway holds, if any
     */
    public function __construct(
        public string $gateway,
        public string $version,
        public array $protocols,
        public string $mode,
        public DateTimeImmutable $reportedAt,
        public ?int $productSheet,
        public int $keySheets,
        public ?string $sheetsDigest,
        public ?int $heartbeat = null,
    ) {}

    /**
     * Reads the report a gateway wrote for the product and environment, or null for one that is no
     * report in the version of the protocol this package reads about this gateway, product and
     * environment. A report that lacks one of MEMBERS is none, and one with a member this package
     * does not know is read past it.
     */
    public static function read(string $gateway, string $json, string $product, string $environment): ?self
    {
        try {
            $report = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($report)
            || array_diff(self::MEMBERS, array_keys($report)) !== []
            || ($report['protocol'] ?? null) !== Protocol::VERSION
            || ($report['kind'] ?? null) !== 'gateway_report'
            || ($report['product'] ?? null) !== $product
            || ($report['environment'] ?? null) !== $environment
            || ($report['gateway'] ?? null) !== $gateway) {
            return null;
        }

        $version = $report['version'] ?? null;
        $protocols = self::protocols($report['protocols'] ?? null);
        $mode = $report['mode'] ?? null;
        $reportedAt = self::time($report['reported_at'] ?? null);
        $productSheet = $report['product_sheet'] ?? null;
        $sequence = is_array($productSheet) ? ($productSheet['sequence'] ?? null) : null;
        $keySheetsReported = $report['key_sheets'] ?? null;
        $keySheets = is_array($keySheetsReported) ? ($keySheetsReported['count'] ?? null) : null;
        $digest = $report['sheets_digest'] ?? null;
        $heartbeat = $report['heartbeat'] ?? null;
        $heartbeatSequence = is_array($heartbeat) ? ($heartbeat['sequence'] ?? null) : null;

        if (! is_string($version) || preg_match('/\A'.self::VERSION.'\z/', $version) !== 1
            || $protocols === null
            || ! in_array($mode, self::MODES, true)
            || ! $reportedAt instanceof DateTimeImmutable
            || ($productSheet !== null && (! is_int($sequence) || $sequence < 1))
            || ($heartbeat !== null && (! is_int($heartbeatSequence) || $heartbeatSequence < 1))
            || ! is_int($keySheets) || $keySheets < 0
            || ($digest !== null && (! is_string($digest) || preg_match('/\A'.self::DIGEST.'\z/', $digest) !== 1))) {
            return null;
        }

        return new self($gateway, $version, $protocols, $mode, $reportedAt, is_int($sequence) ? $sequence : null, $keySheets, is_string($digest) ? $digest : null, is_int($heartbeatSequence) ? $heartbeatSequence : null);
    }

    /**
     * The protocol versions a report lists, one or two whole numbers of at least one and none twice,
     * or null for a value that lists something else.
     *
     * @param  mixed  $value  a value of the decoded report, which can be of any JSON type
     * @return list<int>|null
     */
    private static function protocols(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > 2) {
            return null;
        }

        $protocols = [];

        foreach ($value as $protocol) {
            if (! is_int($protocol) || $protocol < 1 || in_array($protocol, $protocols, true)) {
                return null;
            }

            $protocols[] = $protocol;
        }

        return $protocols;
    }

    /**
     * The time a report names, in UTC to the second and written as the protocol writes it, or null for any
     * other value. `createFromFormat()` reads a day the month does not have as a day of the next month and
     * an hour of 24 as the next day, so a time is taken only where writing it again gives its text.
     *
     * @param  mixed  $value  a value of the decoded report, which can be of any JSON type
     */
    private static function time(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value)) {
            return null;
        }

        $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));

        return $time === false || $time->format('Y-m-d\TH:i:s\Z') !== $value ? null : $time;
    }
}
