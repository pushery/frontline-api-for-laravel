<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Jobs;

use Illuminate\Cache\NullStore;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Lock as LockContract;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Date;
use Pushery\FrontlineApi\Exceptions\SequenceBelowGateways;
use Pushery\FrontlineApi\Jobs\Concerns\EndsItsUniqueLock;
use Pushery\FrontlineApi\Jobs\Concerns\ReadsGatewayReports;
use Pushery\FrontlineApi\Sheets\PublishedSheets;
use Pushery\FrontlineApi\Sheets\SheetSequence;
use Pushery\FrontlineApi\Sheets\SheetsInFlight;
use Pushery\FrontlineApi\Sheets\SheetStore;
use Pushery\FrontlineApi\Signing\Envelope;
use Pushery\FrontlineApi\Signing\PayloadType;
use Pushery\FrontlineApi\Signing\SigningKeys;
use Pushery\FrontlineApi\Support\LockOwnership;
use Pushery\FrontlineApi\Support\Protocol;
use Pushery\FrontlineApi\Support\SheetJson;
use Pushery\FrontlineApi\Support\SheetValue;
use RuntimeException;

/**
 * Publishes the heartbeat: a signed message under a sequence of its own that names how many sheets
 * are current and the digest over them, the SHA-256 over one line `<name> <sequence>` per current
 * sheet, each ended by a line feed, sorted by name in byte order. A sheet is current until it
 * expires, so an expired sheet is left out, as the gateway leaves it out of the same digest over
 * its own sheets. A gateway whose sheets give another digest reconciles at once. It raises no
 * alarm of its own: its `frontline_sheet_age_seconds` shows how many seconds ago the newer of its
 * heartbeat and its product sheet was issued, so an alert on it above 180 sees within three
 * minutes that the heartbeats stopped. Without a current sheet there is no heartbeat.
 *
 * The heartbeat takes its sequence before it reads the current sheets, and waits for every sheet
 * whose publication began before, at most 30 seconds: a gateway compares the heartbeat with each
 * sheet of a lower sequence it holds, so the heartbeat names such a sheet under the sequence the
 * gateway holds it under. A sequence not above the highest one a gateway reports is refused before
 * anything is written: the counter then lags behind the gateways, and a gateway refuses a
 * heartbeat below the one it holds.
 *
 * One heartbeat goes out at a time, under a lock from taking its sequence to the write, so that
 * none reaches the store after a newer one: a gateway that read the newer one refuses
 * the older as stale. A heartbeat that finds the lock held is left out, and the next run of the
 * net sends a new one. One whose lock is no longer its own when it is about to write, because the
 * lock ran out or the cache store lost it, fails without writing, since a newer heartbeat may have
 * gone out meanwhile and the store keeps whichever is written last. One whose lock is still its own
 * then holds it for another minute, where the cache store can extend a lock, and writes while no
 * other heartbeat can take it.
 */
final class PublishHeartbeat implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use EndsItsUniqueLock;
    use Queueable;
    use ReadsGatewayReports;

    /**
     * How long the lock of the heartbeat is held at most, in seconds: from when it is taken, and
     * once more from right before the heartbeat is written, where the cache store can extend a
     * lock.
     */
    private const int LOCK_SECONDS = 60;

    /**
     * How long the heartbeat waits for the sheets in flight below its sequence, in seconds, well
     * inside its lock.
     */
    private const int WAIT_SECONDS = 30;

    public function handle(Repository $config, SheetSequence $sequence, PublishedSheets $published, CacheFactory $cache, RedisFactory $redis): void
    {
        $repository = $cache->store();
        $locks = $repository->getStore();

        // The null store hands every caller a lock it acquires, so it holds no lock either.
        if (! $locks instanceof LockProvider || $locks instanceof NullStore) {
            throw new RuntimeException('The default cache store that cache.default (CACHE_STORE) names cannot hold a lock, and publishing the heartbeat takes one. Name a store that can, such as redis or database.');
        }

        $store = SheetStore::fromConfig($config, $redis);
        $inFlight = new SheetsInFlight($repository, $store->namespace);

        $lock = $locks->lock('frontline-api:publish:'.$store->namespace.'heartbeat', self::LOCK_SECONDS);
        $lock->get(function () use ($config, $sequence, $published, $store, $inFlight, $lock): void {
            $this->publish($config, $sequence, $published, $store, $inFlight, $lock);
        });
    }

    /**
     * @throws SequenceBelowGateways
     */
    private function publish(Repository $config, SheetSequence $sequence, PublishedSheets $published, SheetStore $store, SheetsInFlight $inFlight, LockContract $lock): void
    {
        if ($published->current($store->product, $store->environment) === []) {
            return;
        }

        [$key, $nextKey] = SigningKeys::fromConfig($config);
        $next = $sequence->next($store->product, $store->environment);
        $reported = $this->highestReported($store);

        if ($reported !== null && $next <= $reported[1]) {
            throw SequenceBelowGateways::heartbeat($next, $reported[0], $reported[1]);
        }

        $inFlight->await(self::WAIT_SECONDS);
        $current = $published->current($store->product, $store->environment);

        if ($current === []) {
            return;
        }

        $payload = SheetJson::encode([
            'protocol' => Protocol::VERSION,
            'kind' => 'heartbeat',
            'product' => $store->product,
            'environment' => $store->environment,
            'sequence' => $next,
            'issued_at' => SheetValue::time('heartbeat issued_at', Date::now()),
            'sheets' => count($current),
            'sheets_digest' => PublishedSheets::digest($current),
        ]);

        $envelope = Envelope::sign(PayloadType::Heartbeat, $payload, $key, $nextKey)->toJson();

        if (LockOwnership::lost($lock, self::LOCK_SECONDS)) {
            throw new RuntimeException('The heartbeat was not published: its lock, held for at most '.self::LOCK_SECONDS.' seconds, ran out, or the default cache store lost it, and a newer heartbeat may have gone out since. The next run of the net sends a new one.');
        }

        $store->heartbeat($envelope);
    }
}
