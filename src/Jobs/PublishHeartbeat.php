<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Jobs;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Date;
use Pushery\FrontlineApi\Jobs\Concerns\EndsItsUniqueLock;
use Pushery\FrontlineApi\Sheets\PublishedSheets;
use Pushery\FrontlineApi\Sheets\SheetSequence;
use Pushery\FrontlineApi\Sheets\SheetStore;
use Pushery\FrontlineApi\Signing\Envelope;
use Pushery\FrontlineApi\Signing\PayloadType;
use Pushery\FrontlineApi\Signing\SigningKeys;
use Pushery\FrontlineApi\Support\SheetJson;
use Pushery\FrontlineApi\Support\SheetValue;
use RuntimeException;

/**
 * Publishes the heartbeat: a signed message under a sequence of its own that names how many sheets
 * are current and the digest over them, the SHA-256 over one line `<name> <sequence>` per current
 * sheet, each ended by a line feed, sorted by name in byte order. A sheet is current until it
 * expires, so an expired sheet is left out, as the gateway leaves it out of the same digest over
 * its own sheets. A gateway whose sheets give another digest reconciles at once, and one that
 * misses the heartbeat for three minutes raises the alarm that its sheets are stale. Without a
 * current sheet there is no heartbeat.
 *
 * One heartbeat goes out at a time, under a lock from reading the current sheets to the write,
 * so that none stands in the store below one written before it: a gateway that read the newer
 * one refuses the older as stale. A heartbeat that finds the lock held is left out, and the next
 * run of the net sends a new one.
 */
final class PublishHeartbeat implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use EndsItsUniqueLock;
    use Queueable;

    /**
     * How long the lock of the heartbeat is held at most, in seconds.
     */
    private const int LOCK_SECONDS = 60;

    public function handle(Repository $config, SheetSequence $sequence, PublishedSheets $published, CacheFactory $cache, RedisFactory $redis): void
    {
        $locks = $cache->store()->getStore();

        if (! $locks instanceof LockProvider) {
            throw new RuntimeException('The default cache store cannot hold a lock, and publishing the heartbeat takes one. Use a store that can, such as redis or database.');
        }

        $store = SheetStore::fromConfig($config, $redis);

        $locks->lock('frontline-api:publish:'.$store->namespace.'heartbeat', self::LOCK_SECONDS)->get(function () use ($config, $sequence, $published, $store): void {
            $this->publish($config, $sequence, $published, $store);
        });
    }

    private function publish(Repository $config, SheetSequence $sequence, PublishedSheets $published, SheetStore $store): void
    {
        $current = $published->current($store->product, $store->environment);

        if ($current === []) {
            return;
        }

        [$key, $nextKey] = SigningKeys::fromConfig($config);
        $payload = SheetJson::encode([
            'protocol' => 1,
            'kind' => 'heartbeat',
            'product' => $store->product,
            'environment' => $store->environment,
            'sequence' => $sequence->next($store->product, $store->environment),
            'issued_at' => SheetValue::time('heartbeat issued_at', Date::now()),
            'sheets' => count($current),
            'sheets_digest' => PublishedSheets::digest($current),
        ]);

        $store->heartbeat(Envelope::sign(PayloadType::Heartbeat, $payload, $key, $nextKey)->toJson());
    }
}
