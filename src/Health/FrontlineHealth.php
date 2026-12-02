<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Health;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Pushery\FrontlineApi\Exceptions\StoreNotUsable;
use Pushery\FrontlineApi\Http\GatewaySignature;
use Pushery\FrontlineApi\Http\Middleware\TrustGateway;
use Pushery\FrontlineApi\Keys\KeyScope;
use Pushery\FrontlineApi\Sheets\KeySheet;
use Pushery\FrontlineApi\Sheets\PublishedSheets;
use Pushery\FrontlineApi\Sheets\SheetStore;
use Pushery\FrontlineApi\Status\FrontlineState;
use Pushery\FrontlineApi\Support\Quantity;

/**
 * The health checks of the package. `sheets` asks whether the sheets are current, whether each could
 * go out anew and whether every gateway that reports holds them, and warns about a key sheet too
 * large to reload in under a second;
 * `meter` asks whether the meter stream is read and kept up with, and `signature` whether the
 * signature check is on where a gateway runs, with a secret and an address of the gateway it can
 * take a request by. Each answers ok, a warning or a failure, with a line that says what to do.
 *
 * Show them on a health page of your own, wrapped in the checks of the library you use for it. None
 * of them listens to Laravel's `DiagnosingHealth`, the event the gateway's health probe fires, so a
 * stale sheet or a stopped stream never takes a server out of the gateway's rotation.
 */
final readonly class FrontlineHealth
{
    /**
     * The minutes after which a sheet counts as stale while the configuration names none: a sheet
     * is renewed after 20 hours even when nothing changed.
     */
    public const int DEFAULT_SHEET_STALE_AFTER_MINUTES = 1320;

    /**
     * The minutes after which the meter stream counts as stopped while the configuration names none:
     * it is read every minute.
     */
    public const int DEFAULT_METER_STALE_AFTER_MINUTES = 5;

    /**
     * The seconds a gateway gets after a publication before a report that names older sheets counts:
     * it reports once a minute and takes a new sheet within seconds.
     */
    public const int GATEWAY_GRACE_SECONDS = 120;

    /**
     * The hours a lost batch or a discarded entry is warned about.
     */
    public const int RECENT_HOURS = 24;

    public function __construct(private Container $container, private Repository $config) {}

    /**
     * Reads the state and judges it.
     *
     * @return list<HealthResult>
     */
    public function check(): array
    {
        try {
            $state = FrontlineState::read($this->config, $this->container->make(RedisFactory::class), $this->container->make(PublishedSheets::class));
        } catch (StoreNotUsable $notUsable) {
            return [
                new HealthResult('sheets', HealthStatus::Failed, $notUsable->getMessage()),
                new HealthResult('meter', HealthStatus::Failed, $notUsable->getMessage()),
                $this->signature(),
            ];
        }

        return $this->judge($state);
    }

    /**
     * @return list<HealthResult>
     */
    public function judge(FrontlineState $state): array
    {
        return [$this->sheets($state), $this->meter($state), $this->signature()];
    }

    public function sheets(FrontlineState $state): HealthResult
    {
        $limit = $this->minutes('sheet_stale_after_minutes', self::DEFAULT_SHEET_STALE_AFTER_MINUTES);
        $current = $state->current();

        if (! isset($current['product'])) {
            foreach ($state->sheets as $sheet) {
                if ($sheet['name'] === 'product') {
                    return new HealthResult('sheets', HealthStatus::Failed, 'The product sheet published at '.$this->utc($sheet['published_at']).' expired at '.$this->utc($sheet['expires_at']).', and a gateway without a current product sheet answers every request with 503. Check that the scheduler and a queue worker run, then run php artisan frontline:publish.');
                }
            }

            return new HealthResult('sheets', HealthStatus::Failed, 'No product sheet has been published. Check that the scheduler and a queue worker run, then run php artisan frontline:publish.');
        }

        foreach ($state->sheets as $sheet) {
            if ($sheet['refused_at'] instanceof DateTimeImmutable) {
                return new HealthResult('sheets', HealthStatus::Failed, 'The sheet "'.$sheet['name'].'" could not go out anew at '.$this->utc($sheet['refused_at']).', and the gateways keep the one published at '.$this->utc($sheet['published_at']).', '.$this->missedWhileKept($sheet['name']).' '.($sheet['refused_reason'] ?? ''));
            }
        }

        $newest = null;

        foreach ($state->sheets as $sheet) {
            $minutes = intdiv($state->now->getTimestamp() - $sheet['published_at']->getTimestamp(), 60);
            $newest = $newest === null || $sheet['published_at'] > $newest ? $sheet['published_at'] : $newest;

            // A sheet that withdraws a scope is not renewed; it lives out its lifetime and goes.
            if (! $sheet['withdrawn'] && $minutes > $limit) {
                return new HealthResult('sheets', HealthStatus::Failed, 'The sheet "'.$sheet['name'].'" was last published '.$minutes.' minutes ago, past the '.Quantity::of($limit, 'minute', 'minutes').' its renewal allows. Check that the scheduler and a queue worker run, then run php artisan frontline:publish.');
            }
        }

        if (! $state->storeReadable) {
            return new HealthResult('sheets', HealthStatus::Failed, 'The store could not be read, so the gateways get no new sheet. Check the connection frontline-api.store.connection names.');
        }

        $digest = PublishedSheets::digest($current);

        foreach ($state->gateways as $report) {
            if ($report->sheetsDigest !== $digest && $report->reportedAt->getTimestamp() - ($newest?->getTimestamp() ?? 0) >= self::GATEWAY_GRACE_SECONDS) {
                return new HealthResult('sheets', HealthStatus::Failed, 'The gateway "'.$report->gateway.'" holds other sheets than the ones published: product sheet '.($report->productSheet ?? 'none').' where '.$current['product'].' is current. Check that it reaches the store.');
            }
        }

        if ($state->unreadableReports !== []) {
            return new HealthResult('sheets', HealthStatus::Warning, 'The report of the gateway "'.$state->unreadableReports[0].'" is no report this package reads. Check that the gateway and this package speak the same protocol.');
        }

        foreach ($state->sheets as $sheet) {
            $scope = SheetStore::keyScopeOf($sheet['name']);
            $keys = $sheet['key_count'] ?? 0;

            if ($scope instanceof KeyScope && $keys > KeySheet::KEYS_RELOADED_UNDER_A_SECOND) {
                return new HealthResult('sheets', HealthStatus::Warning, 'The key sheet "'.$sheet['name'].'" lists '.number_format($keys).' keys. A gateway reloads a key sheet of up to '.number_format(KeySheet::KEYS_RELOADED_UNDER_A_SECOND).' keys in under a second; a larger one slows the requests each reload meets, and one of more than '.number_format(KeySheet::LARGEST_KEY_COUNT).' keys it refuses. '.KeySheet::howToShrink($scope));
            }
        }

        return new HealthResult('sheets', HealthStatus::Ok, 'Every sheet is current ('.count($current).' published), and every gateway that reports holds them ('.count($state->gateways).' reporting).');
    }

    public function meter(FrontlineState $state): HealthResult
    {
        $limit = $this->minutes('meter_stale_after_minutes', self::DEFAULT_METER_STALE_AFTER_MINUTES);
        $meter = $state->meter;
        $recent = $state->now->getTimestamp() - self::RECENT_HOURS * 3600;

        if (! $state->storeReadable) {
            return new HealthResult('meter', HealthStatus::Failed, 'The store could not be read, so the meter stream is not counted. Check the connection frontline-api.store.connection names.');
        }

        if (! $meter->readAt instanceof DateTimeImmutable) {
            return new HealthResult('meter', HealthStatus::Failed, 'The meter stream has not been read yet. Check that the scheduler and a queue worker run.');
        }

        $minutes = intdiv($state->now->getTimestamp() - $meter->readAt->getTimestamp(), 60);

        if ($minutes > $limit) {
            return new HealthResult('meter', HealthStatus::Failed, 'The meter stream was last read '.$minutes.' minutes ago, past the '.Quantity::of($limit, 'minute', 'minutes').' allowed. Check that the scheduler and a queue worker run.');
        }

        $behind = intdiv($meter->behindSeconds($state->now), 60);

        if ($behind > $limit) {
            return new HealthResult('meter', HealthStatus::Failed, 'The oldest batch not yet counted was added '.$behind.' minutes ago, past the '.Quantity::of($limit, 'minute', 'minutes').' allowed. Check that the queue worker keeps up with the meter.');
        }

        foreach ($meter->boots as $boot) {
            if ($boot['lost_at'] !== null && $boot['lost_at']->getTimestamp() >= $recent) {
                return new HealthResult('meter', HealthStatus::Warning, 'The gateway "'.$boot['gateway'].'" lost '.Quantity::of($boot['lost'], 'batch', 'batches').' since its start, the last within '.self::RECENT_HOURS.' hours: a batch is lost when the stream drops it before it is counted. Check that the meter is read every minute and that the stream holds enough entries.');
            }
        }

        if ($meter->discardedAt instanceof DateTimeImmutable && $meter->discardedAt->getTimestamp() >= $recent) {
            return new HealthResult('meter', HealthStatus::Warning, 'This package discarded '.Quantity::of($meter->discarded, 'entry', 'entries').' of the meter stream, the last within '.self::RECENT_HOURS.' hours. '.($meter->discardedReason === null ? '' : $meter->discardedReason.' ').'Check that the gateways and this package speak the same protocol.');
        }

        return new HealthResult('meter', HealthStatus::Ok, 'The meter stream was last read at '.$meter->readAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z').', and no batch has waited longer than '.Quantity::of($limit, 'minute', 'minutes').' to be counted.');
    }

    public function signature(): HealthResult
    {
        $application = $this->container->make(Application::class);
        $environment = $application->environment();
        $withoutGateway = $application->environment('local', 'testing') === true;

        if ($this->config->get('frontline-api.gateway.require_signature') === false) {
            if ($withoutGateway) {
                return new HealthResult('signature', HealthStatus::Ok, 'The signature check is off in the environment "'.$environment.'", where no gateway runs.');
            }

            return new HealthResult('signature', HealthStatus::Failed, 'frontline-api.gateway.require_signature (FRONTLINE_API_REQUIRE_SIGNATURE) is off in the environment "'.$environment.'". The check stays on there regardless; remove the setting.');
        }

        if (! $withoutGateway) {
            if (! $this->holdsUsableSecret('frontline-api.gateway.secret')) {
                return new HealthResult('signature', HealthStatus::Failed, 'frontline-api.gateway.secret (FRONTLINE_API_GATEWAY_SECRET) holds no secret the gateway can sign with, so every request of the gateway gets the 404 of an unknown path. Set it to the secret the gateway signs with, at least 43 characters of A-Z, a-z, 0-9, - and _.');
            }

            [$addresses, $unreadable] = $this->gatewayAddresses();

            if ($addresses === 0) {
                return new HealthResult('signature', HealthStatus::Failed, 'frontline-api.gateway.addresses (FRONTLINE_API_GATEWAY_ADDRESSES) holds no IP address, so no request counts as sent by the gateway: its public name, scheme and client address are never read, and no route on the public name of the API host matches it. List each address the gateway connects from, without a range or a port.');
            }

            $previous = $this->config->get('frontline-api.gateway.previous_secret');

            if ($previous !== null && $previous !== '' && ! $this->holdsUsableSecret('frontline-api.gateway.previous_secret')) {
                return new HealthResult('signature', HealthStatus::Warning, 'frontline-api.gateway.previous_secret (FRONTLINE_API_GATEWAY_PREVIOUS_SECRET) holds no secret the gateway can sign with, so a request signed with it gets the 404 of an unknown path. Set it to at least 43 characters of A-Z, a-z, 0-9, - and _, or remove it once the change of secrets is over.');
            }

            if ($unreadable !== null) {
                return new HealthResult('signature', HealthStatus::Warning, 'frontline-api.gateway.addresses (FRONTLINE_API_GATEWAY_ADDRESSES) holds "'.$unreadable.'", which is no IP address and matches no connection, so a request from the address it was meant to name never counts as sent by the gateway. List each address the gateway connects from, without a range or a port.');
            }
        }

        return new HealthResult('signature', HealthStatus::Ok, 'Every request on the API host needs the signature of the gateway.');
    }

    /**
     * How many entries of `frontline-api.gateway.addresses` are IP addresses, by the rule the trust in
     * the gateway compares a connection with, and the first entry that is none.
     *
     * @return array{int, string|null}
     */
    private function gatewayAddresses(): array
    {
        $entries = $this->config->get('frontline-api.gateway.addresses');
        $addresses = 0;
        $unreadable = null;

        foreach (is_array($entries) ? $entries : [] as $entry) {
            if (is_string($entry) && TrustGateway::addressOf($entry) !== null) {
                $addresses++;
            } else {
                $unreadable ??= is_string($entry) ? $entry : get_debug_type($entry);
            }
        }

        return [$addresses, $unreadable];
    }

    /**
     * Whether a setting holds a secret the gateway can sign with, by the rule the entrance accepts a
     * secret with at all.
     */
    private function holdsUsableSecret(string $key): bool
    {
        $secret = $this->config->get($key);

        return is_string($secret) && GatewaySignature::isUsableMaterial($secret);
    }

    /**
     * What the gateways go without while they keep a sheet that could not go out anew: the product
     * sheet holds the routes and the tiers, a key sheet the keys.
     */
    private function missedWhileKept(string $sheet): string
    {
        return match ($sheet) {
            'product' => 'without the routes blocked and the routes and tiers changed since then.',
            default => 'in which a key revoked since then still works.',
        };
    }

    /**
     * A time as the checks write it: UTC, whole seconds and a `Z`.
     */
    private function utc(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    private function minutes(string $key, int $default): int
    {
        $minutes = $this->config->get('frontline-api.health.'.$key);

        return is_int($minutes) && $minutes >= 1 ? $minutes : $default;
    }
}
