<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Status;

use DateTimeImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Date;
use Pushery\FrontlineApi\Exceptions\StoreNotUsable;
use Pushery\FrontlineApi\Meter\MeterStream;
use Pushery\FrontlineApi\Models\MeterCount;
use Pushery\FrontlineApi\Sheets\PublishedSheets;
use Pushery\FrontlineApi\Sheets\SheetStore;
use Throwable;

/**
 * Everything the health checks and `frontline:status` judge, read once: the sheets last published,
 * the reports of the gateways, and the reading of the meter stream.
 *
 * The store is read for the reports and for the oldest entry of the stream not yet counted. When it
 * cannot be read, `storeReadable` is false and both are left empty, so the database's records
 * still show.
 *
 * @internal
 */
final readonly class FrontlineState
{
    /**
     * @param  list<array{name: string, sequence: int, digest: string, published_at: DateTimeImmutable, expires_at: DateTimeImmutable, withdrawn: bool, key_count: int|null, refused_at: DateTimeImmutable|null, refused_reason: string|null}>  $sheets
     * @param  list<GatewayReport>  $gateways
     * @param  list<string>  $unreadableReports  the gateways whose report is no report this package reads
     */
    public function __construct(
        public string $product,
        public string $environment,
        public DateTimeImmutable $now,
        public array $sheets,
        public array $gateways,
        public array $unreadableReports,
        public MeterState $meter,
        public bool $storeReadable,
    ) {}

    /**
     * Reads the state of the product and environment the configuration names, refused wherever
     * SheetStore::fromConfig() refuses the store the configuration names. The database is read
     * before and after the store, and a database that does not answer or lacks a table of the
     * package throws its own exception.
     *
     * @throws StoreNotUsable
     * @throws QueryException
     */
    public static function read(Repository $config, RedisFactory $redis, PublishedSheets $published): self
    {
        $store = SheetStore::fromConfig($config, $redis);
        $meter = MeterState::read(MeterCount::resolve()->getConnection(), $store->product, $store->environment);
        $gateways = [];
        $unreadable = [];
        $readable = true;

        try {
            foreach ($store->reports() as $name => $json) {
                $gateway = (string) $name;
                $report = GatewayReport::read($gateway, $json, $store->product, $store->environment);

                if ($report instanceof GatewayReport) {
                    $gateways[] = $report;
                } else {
                    $unreadable[] = $gateway;
                }
            }

            $meter = $meter->withOldestUnread(array_key_first($store->meter()->after($meter->position ?? MeterStream::START, 1)));
        } catch (Throwable) {
            [$gateways, $unreadable, $readable] = [[], [], false];
        }

        return new self(
            $store->product,
            $store->environment,
            Date::now()->toDateTimeImmutable(),
            $published->published($store->product, $store->environment),
            $gateways,
            $unreadable,
            $meter,
            $readable,
        );
    }

    /**
     * The sequence of each sheet whose lifetime has not ended, by name: the sheets a heartbeat names
     * and a gateway counts.
     *
     * @return array<string, int>
     */
    public function current(): array
    {
        $current = [];

        foreach ($this->sheets as $sheet) {
            if ($sheet['expires_at']->getTimestamp() > $this->now->getTimestamp()) {
                $current[$sheet['name']] = $sheet['sequence'];
            }
        }

        return $current;
    }
}
