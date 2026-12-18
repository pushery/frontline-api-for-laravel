<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Meter;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use Pushery\FrontlineApi\Exceptions\MeterBatchRefused;
use Pushery\FrontlineApi\Routing\DeclaredValue;
use Pushery\FrontlineApi\Support\Protocol;
use stdClass;

/**
 * A meter batch a gateway added to the stream: the counts of the requests it saw in one to five
 * seconds, named by the gateway, the id of its start and the batch's number since that start.
 *
 * It is read the way the protocol's schema of a meter batch describes it and refused as a whole when
 * a value breaks a rule, so a count the package cannot place is never guessed.
 *
 * @internal
 */
final readonly class MeterBatch
{
    private const int LARGEST_INTEGER = 9007199254740991;

    private const int MOST_ENTRIES = 10000;

    /**
     * The members of a batch, each one required and no other taken, as the schema lists them.
     */
    public const array FIELDS = ['protocol', 'kind', 'product', 'environment', 'gateway', 'boot', 'batch', 'sent_at', 'entries'];

    /**
     * The members of an entry, each one required and no other taken, as the schema lists them.
     */
    public const array ENTRY_FIELDS = ['minute', 'sheet', 'key_id', 'route', 'operation', 'outcome', 'status_class', 'duration', 'reason', 'count'];

    /**
     * The outcomes the schema allows an entry.
     */
    public const array OUTCOMES = ['forwarded', 'cached', 'unknown_route', 'malformed', 'unauthenticated', 'forbidden', 'rate_limited', 'overloaded', 'unavailable', 'blocked', 'backend_error', 'would_refuse'];

    /**
     * The status classes of a forwarded or cached request.
     */
    public const array STATUS_CLASSES = ['1xx', '2xx', '3xx', '4xx', '5xx'];

    /**
     * The duration buckets of a forwarded request.
     */
    public const array DURATIONS = ['le_50ms', 'le_100ms', 'le_250ms', 'le_500ms', 'le_1s', 'le_2500ms', 'le_5s', 'le_10s', 'gt_10s'];

    /**
     * The reasons of a request a gateway in observe mode would have refused.
     */
    public const array REASONS = ['unknown_route', 'malformed', 'unauthenticated', 'forbidden', 'rate_limited', 'overloaded'];

    /**
     * The form of a gateway's name, as the schemas of a meter batch and of a gateway's report write
     * it between their anchors. The store passes over a gateway whose name is of another form.
     */
    public const string GATEWAY = '[a-z0-9][a-z0-9.-]{0,62}';

    /**
     * The form of the id of a gateway's start, a UUID of version 7, as the schema writes it between
     * its anchors.
     */
    public const string BOOT = '[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';

    /**
     * The form of the time a batch was sent, in UTC to the second, as the schema writes it between
     * its anchors.
     */
    public const string TIME = '[0-9]{4}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12][0-9]|3[01])T(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]Z';

    /**
     * The form of the minute an entry counts, the start of a minute in UTC, as the schema writes it
     * between its anchors.
     */
    public const string MINUTE = '[0-9]{4}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12][0-9]|3[01])T(?:[01][0-9]|2[0-3]):[0-5][0-9]:00Z';

    /**
     * The form of the key sheet an entry names, the one of the product scope or one of a tenant, as
     * the schema writes it between its anchors.
     */
    public const string SHEET = 'keys(?::[a-z0-9]{1,32})?';

    /**
     * The form of the key id an entry names, as the schema writes it between its anchors.
     */
    public const string KEY_ID = '[a-z0-9]{12}';

    /**
     * The form of the route an entry names, as the schema writes it between its anchors.
     */
    public const string ROUTE = '[a-z0-9][a-z0-9._-]{0,127}';

    /**
     * @param  list<MeterEntry>  $entries
     */
    public function __construct(public string $gateway, public string $boot, public int $batch, public array $entries) {}

    /**
     * Reads the payload of a stream entry as a batch of the product and environment whose stream it
     * comes from. A refusal names the rule the payload breaks, and of its values only a protocol
     * given as a whole number.
     *
     * @throws MeterBatchRefused
     */
    public static function read(?string $payload, string $product, string $environment): self
    {
        if ($payload === null) {
            throw MeterBatchRefused::because('the entry holds no payload');
        }

        try {
            $batch = json_decode($payload, false, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw MeterBatchRefused::because('the payload is no JSON this package reads');
        }

        if (! $batch instanceof stdClass) {
            throw MeterBatchRefused::because('the payload is no JSON object');
        }

        $fields = self::fields($batch, self::FIELDS, 'the batch');
        $protocol = $fields['protocol'];

        if ($protocol !== Protocol::VERSION) {
            throw MeterBatchRefused::because(is_int($protocol) ? 'the protocol '.$protocol.' is not one this package reads' : 'the protocol is not one this package reads');
        }

        if ($fields['kind'] !== 'meter_batch') {
            throw MeterBatchRefused::because('the kind is not meter_batch');
        }

        if ($fields['product'] !== $product || $fields['environment'] !== $environment) {
            throw MeterBatchRefused::because('the batch names another product or environment than the stream it stands in');
        }

        $gateway = self::matching($fields['gateway'], '/\A'.self::GATEWAY.'\z/', 'the gateway is no name the protocol allows');
        $boot = self::matching($fields['boot'], '/\A'.self::BOOT.'\z/', 'the boot is no UUID of version 7');
        $number = self::integer($fields['batch'], 'the batch number is no integer from 1 to 2^53 - 1');
        self::matching($fields['sent_at'], '/\A'.self::TIME.'\z/', 'the time the batch was sent is no time in UTC to the second');

        $entries = $fields['entries'];

        if (! is_array($entries) || ! array_is_list($entries) || $entries === [] || count($entries) > self::MOST_ENTRIES) {
            throw MeterBatchRefused::because('the entries are no list of 1 to 10,000');
        }

        $read = [];

        foreach ($entries as $index => $entry) {
            $read[] = self::entry($entry, 'entry '.($index + 1));
        }

        return new self($gateway, $boot, $number, $read);
    }

    /**
     * @param  mixed  $entry  an item of the decoded list of entries, which can be of any JSON type
     */
    private static function entry(mixed $entry, string $whose): MeterEntry
    {
        if (! $entry instanceof stdClass) {
            throw MeterBatchRefused::because($whose.' is no JSON object');
        }

        $fields = self::fields($entry, self::ENTRY_FIELDS, $whose);
        $minute = self::minute($fields['minute'], $whose);
        $sheet = $fields['sheet'] === null ? '' : self::matching($fields['sheet'], '/\A'.self::SHEET.'\z/', $whose.': the sheet is no key sheet the protocol names');
        $keyId = $fields['key_id'] === null ? '' : self::matching($fields['key_id'], '/\A'.self::KEY_ID.'\z/', $whose.': the key id is no 12 letters and digits');
        $route = $fields['route'] === null ? '' : self::matching($fields['route'], '/\A'.self::ROUTE.'\z/', $whose.': the route is no name the protocol allows');
        $operation = $fields['operation'] === null ? '' : self::matching($fields['operation'], DeclaredValue::OPERATION, $whose.': the operation is no name the protocol allows');
        $outcome = self::oneOf($fields['outcome'], self::OUTCOMES, $whose.': the outcome is not one the protocol defines');
        $statusClass = $fields['status_class'] === null ? '' : self::oneOf($fields['status_class'], self::STATUS_CLASSES, $whose.': the status class is not one the protocol defines');
        $duration = $fields['duration'] === null ? '' : self::oneOf($fields['duration'], self::DURATIONS, $whose.': the duration is not one the protocol defines');
        $reason = $fields['reason'] === null ? '' : self::oneOf($fields['reason'], self::REASONS, $whose.': the reason is not one the protocol defines');
        $count = self::integer($fields['count'], $whose.': the count is no integer from 1 to 2^53 - 1');

        if (($statusClass !== '') !== in_array($outcome, ['forwarded', 'cached'], true)) {
            throw MeterBatchRefused::because($whose.': a status class comes with a forwarded or cached request and with no other');
        }

        if (($duration !== '') !== ($outcome === 'forwarded')) {
            throw MeterBatchRefused::because($whose.': a duration comes with a forwarded request and with no other');
        }

        if (($reason !== '') !== ($outcome === 'would_refuse')) {
            throw MeterBatchRefused::because($whose.': a reason comes with the outcome would_refuse and with no other');
        }

        if (($sheet !== '') !== ($keyId !== '')) {
            throw MeterBatchRefused::because($whose.': a key id and its key sheet come together or not at all');
        }

        return new MeterEntry($minute, $sheet, $keyId, $route, $operation, $outcome, $statusClass, $duration, $reason, $count);
    }

    /**
     * The fields of a JSON object, refused unless they are exactly the ones named.
     *
     * @param  list<string>  $names
     * @return array<array-key, mixed>
     */
    private static function fields(stdClass $object, array $names, string $whose): array
    {
        $fields = get_object_vars($object);

        foreach ($names as $name) {
            if (! array_key_exists($name, $fields)) {
                throw MeterBatchRefused::because($whose.' lacks the field '.$name);
            }
        }

        if (count($fields) !== count($names)) {
            throw MeterBatchRefused::because($whose.' holds a field the protocol does not define');
        }

        return $fields;
    }

    /**
     * @param  mixed  $value  a value of the decoded payload, which can be of any JSON type
     */
    private static function minute(mixed $value, string $whose): DateTimeImmutable
    {
        $text = self::matching($value, '/\A'.self::MINUTE.'\z/', $whose.': the minute is no start of a minute in UTC');
        $minute = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $text, new DateTimeZone('UTC'));

        if ($minute === false || $minute->format('Y-m-d\TH:i:s\Z') !== $text) {
            throw MeterBatchRefused::because($whose.': the minute names a day the calendar does not have');
        }

        return $minute;
    }

    /**
     * @param  mixed  $value  a value of the decoded payload, which can be of any JSON type
     */
    private static function matching(mixed $value, string $pattern, string $rule): string
    {
        if (! is_string($value) || preg_match($pattern, $value) !== 1) {
            throw MeterBatchRefused::because($rule);
        }

        return $value;
    }

    /**
     * @param  mixed  $value  a value of the decoded payload, which can be of any JSON type
     * @param  list<string>  $allowed
     */
    private static function oneOf(mixed $value, array $allowed, string $rule): string
    {
        if (! is_string($value) || ! in_array($value, $allowed, true)) {
            throw MeterBatchRefused::because($rule);
        }

        return $value;
    }

    /**
     * @param  mixed  $value  a value of the decoded payload, which can be of any JSON type
     */
    private static function integer(mixed $value, string $rule): int
    {
        if (! is_int($value) || $value < 1 || $value > self::LARGEST_INTEGER) {
            throw MeterBatchRefused::because($rule);
        }

        return $value;
    }
}
