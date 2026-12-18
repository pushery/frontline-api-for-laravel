<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Jobs;

use DateTimeImmutable;
use Illuminate\Cache\NullStore;
use Illuminate\Container\Container as ServiceContainer;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Lock as LockContract;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use Pushery\FrontlineApi\Exceptions\SequenceBelowGateways;
use Pushery\FrontlineApi\Exceptions\SheetTooLarge;
use Pushery\FrontlineApi\Exceptions\StoreNotUsable;
use Pushery\FrontlineApi\Jobs\Concerns\ReadsGatewayReports;
use Pushery\FrontlineApi\Sheets\PublishedSheet;
use Pushery\FrontlineApi\Sheets\PublishedSheets;
use Pushery\FrontlineApi\Sheets\SheetHeader;
use Pushery\FrontlineApi\Sheets\SheetSequence;
use Pushery\FrontlineApi\Sheets\SheetsInFlight;
use Pushery\FrontlineApi\Sheets\SheetStore;
use Pushery\FrontlineApi\Signing\Envelope;
use Pushery\FrontlineApi\Signing\PayloadType;
use Pushery\FrontlineApi\Signing\SigningKey;
use Pushery\FrontlineApi\Signing\SigningKeys;
use Pushery\FrontlineApi\Support\LockOwnership;
use Pushery\FrontlineApi\Support\SheetValue;
use RuntimeException;
use Throwable;

/**
 * The way every sheet the package publishes goes: under the lock of the sheet, from building its
 * content to announcing it, the job leaves a sheet alone while the store holds it unchanged, its
 * renewal is not due and its record notes no refusal. Otherwise it takes the next sequence, signs
 * the payload in an envelope, writes the envelope to the object storage and then to the store,
 * which announces it, and records what went out. From before it takes the sequence until its
 * publication has ended, the sheet counts as in flight, and the heartbeat waits for it.
 *
 * A sheet whose envelope would hold more bytes than a gateway loads is refused before it takes a
 * sequence, and the record of the sheet in effect notes the refusal. A sequence not above the
 * highest one a gateway reports, or one the store already holds for the sheet, is refused before
 * the copy, and noted the same way. Every other failure while the job holds the lock is noted with
 * its message as well, such as a signing key, a source, a disk or a store the job cannot use: the
 * gateways keep the sheet in effect until the next publication goes out, and the note lets the
 * health check `sheets` say so at once. So is a job the queue worker ends at its timeout, or fails
 * after its last attempt because the process running it stopped, with the message of the worker:
 * failed() writes the note the job could not write itself.
 *
 * The lock keeps two publications of one sheet from overtaking each other. A sheet whose content
 * has not changed goes out again once 20 hours have passed, well inside the day after which the
 * gateways expect a new sequence, and at once when the store lost it or its record notes a refusal:
 * a publication that outlived its lock may have written its copy over a newer one before the store
 * refused it. A sheet that withdraws a scope is not renewed, and once it has expired it is removed
 * from the store, its index, the object storage and the record. While the disk does not remove its
 * copy, the record stays with the refusal noted, and the next run tries again. A withdrawal that
 * finds the sheet in neither the record nor the index of the store publishes nothing.
 *
 * @phpstan-type Published array{name: string, sequence: int, digest: string, published_at: DateTimeImmutable, expires_at: DateTimeImmutable, withdrawn: bool, key_count: int|null, refused_at: DateTimeImmutable|null, refused_reason: string|null}
 */
abstract class PublishesSheet implements ShouldQueue
{
    use Queueable;
    use ReadsGatewayReports;

    /**
     * How long an unchanged sheet stands before it is published again under a new sequence.
     */
    public const int RENEW_AFTER_SECONDS = 72000;

    /**
     * How long the lock of a sheet is held at most, in seconds: from when it is taken, and once
     * more from right before the sheet is written, where the cache store can extend a lock.
     */
    private const int LOCK_SECONDS = 60;

    /**
     * The days a sheet counts while the config names no lifetime from 3 to 7 days: the protocol
     * allows at most 7, and a sheet of 3 days, renewed after 20 hours, stays above the 48 hours
     * below which an alert on a gateway's expiry metrics warns that a sheet expires soon.
     */
    private const int LIFETIME_DAYS = 7;

    /**
     * The disk of the copies where `frontline-api.copies.disk` names none, the default of the
     * shipped config file.
     *
     * @internal
     */
    public const string DEFAULT_COPIES_DISK = 'frontline';

    /**
     * Publish also while the store holds the sheet unchanged, as the way back from a damaged sheet.
     */
    public bool $force = false;

    /**
     * How long a publication waits for the lock of the sheet another one holds, in seconds: half
     * the 60 seconds a queue worker gives a job by default, so a publication that gets the lock
     * keeps at least the other half to publish, and one that does not get it in time ends with a
     * LockTimeoutException.
     */
    public int $waitSeconds = 30;

    /**
     * Publishes the sheet, and returns what went out, or null when nothing did: the sheet stood
     * unchanged, or a withdrawn sheet had expired and was removed, now or by an earlier run.
     */
    public function handle(Repository $config, SheetSequence $sequence, PublishedSheets $published, CacheFactory $cache, RedisFactory $redis, FilesystemFactory $filesystems, Container $container): ?PublishedSheet
    {
        $repository = $cache->store();
        $locks = $repository->getStore();

        // The null store hands every caller a lock it acquires, so it holds no lock either.
        if (! $locks instanceof LockProvider || $locks instanceof NullStore) {
            throw new RuntimeException('The default cache store that cache.default (CACHE_STORE) names cannot hold a lock, and publishing a sheet takes one. Name a store that can, such as redis or database.');
        }

        $store = SheetStore::fromConfig($config, $redis);
        $sheet = $this->sheet();
        $inFlight = new SheetsInFlight($repository, $store->namespace);
        $lock = $locks->lock('frontline-api:publish:'.$store->namespace.$sheet, self::LOCK_SECONDS);
        $result = $lock->block(
            $this->waitSeconds,
            fn (): ?PublishedSheet => $this->publish($config, $sequence, $published, $store, $sheet, $filesystems, $container, $inFlight, $lock),
        );

        return $result instanceof PublishedSheet ? $result : null;
    }

    /**
     * Notes the failure of a job that could not note it itself: one the queue worker ended at its
     * timeout, or failed after its last attempt because the process running it stopped. Every
     * other failure came while the job held the lock of the sheet, where the publication noted it
     * already, or before, as a wait for the lock that another publication of the sheet held, and
     * that publication decides what becomes of the sheet. A note that cannot be written changes
     * nothing, since the job has failed already.
     */
    public function failed(?Throwable $exception): void
    {
        if (! $exception instanceof MaxAttemptsExceededException) {
            return;
        }

        try {
            $container = ServiceContainer::getInstance();
            $store = SheetStore::fromConfig($container->make(Repository::class), $container->make(RedisFactory::class));
            $container->make(PublishedSheets::class)->refuse($store->product, $store->environment, $this->sheet(), $exception->getMessage(), Date::now());
        } catch (Throwable) {
            // The worker has recorded the failure already and goes on with the next job.
        }
    }

    /**
     * The name of the sheet in the store: `product`, `keys` or `keys:<tenant>`.
     */
    abstract protected function sheet(): string;

    abstract protected function payloadType(): PayloadType;

    /**
     * The content of the sheet without its header, built under the lock: the bytes whose digest
     * tells whether the sheet changed.
     */
    abstract protected function content(Container $container): string;

    /**
     * The payload of the sheet: the header, and the content content() built.
     */
    abstract protected function payload(SheetHeader $header, string $content): string;

    /**
     * Whether the sheet withdraws a scope: it is then not renewed, and removed once it expired.
     */
    protected function withdraws(): bool
    {
        return false;
    }

    /**
     * The keys the content content() built lists, or null for a sheet that is no key sheet.
     */
    protected function keyCount(): ?int
    {
        return null;
    }

    /**
     * Refuses a sheet whose envelope a gateway would not load, before the sheet takes a sequence.
     * The header carries the largest sequence a sheet can take, so a size counted with it is never
     * below the size of the envelope that would go out. The payload is built to be counted; a sheet
     * that counts its size without building it overrides this.
     *
     * @throws SheetTooLarge
     */
    protected function refuseOversized(SheetHeader $largest, string $content, SigningKey $key, ?SigningKey $next): void
    {
        $bytes = Envelope::length($this->payloadType(), strlen($this->payload($largest, $content)), $key, $next);

        if (! Envelope::fits($bytes)) {
            throw SheetTooLarge::envelopeOf($this->sheet(), $bytes);
        }
    }

    /**
     * The end of the lifetime of the sheet about to go out: by default the lifetime the
     * configuration sets, counted from its issue.
     *
     * @param  Published|null  $last  the sheet last published under the name
     */
    protected function expiresAt(DateTimeImmutable $issuedAt, DateTimeImmutable $lifetimeEnd, ?array $last): DateTimeImmutable
    {
        return $lifetimeEnd;
    }

    /**
     * Publishes the sheet under its lock. Whatever stops the publication there leaves its message
     * as a note on the record of the sheet in effect, which the health check `sheets` reports, and
     * the job fails with it: a sheet larger than a gateway loads, a sequence not above the highest a
     * gateway reports or the one the store holds, a lock that is no longer its own, and a signing
     * key, a source, a disk or a store the job cannot use. A note that cannot be written changes
     * nothing about the failure the job ends with.
     *
     * @throws SheetTooLarge
     * @throws SequenceBelowGateways
     * @throws StoreNotUsable
     */
    private function publish(Repository $config, SheetSequence $sequence, PublishedSheets $published, SheetStore $store, string $sheet, FilesystemFactory $filesystems, Container $container, SheetsInFlight $inFlight, LockContract $lock): ?PublishedSheet
    {
        try {
            return $this->publishUnderLock($config, $sequence, $published, $store, $sheet, $filesystems, $container, $inFlight, $lock);
        } catch (Throwable $failure) {
            try {
                $published->refuse($store->product, $store->environment, $sheet, $failure->getMessage(), Date::now());
            } catch (Throwable) {
                // The job still fails with what stopped the publication, rethrown below.
            }

            throw $failure;
        }
    }

    private function publishUnderLock(Repository $config, SheetSequence $sequence, PublishedSheets $published, SheetStore $store, string $sheet, FilesystemFactory $filesystems, Container $container, SheetsInFlight $inFlight, LockContract $lock): ?PublishedSheet
    {
        $now = Date::now()->toImmutable();
        $last = $published->last($store->product, $store->environment, $sheet);

        if ($this->withdraws() && $last !== null && $last['withdrawn'] && $last['expires_at']->getTimestamp() <= $now->getTimestamp()) {
            $store->withdraw($sheet);
            $path = $this->copyPath($store, $sheet);

            if (! $this->copies($config, $filesystems)->delete($path)) {
                throw StoreNotUsable::copyNotRemoved($this->disk($config), $path);
            }

            $published->forget($store->product, $store->environment, $sheet);

            return null;
        }

        // A withdrawal that finds neither a record nor an entry in the index runs after the removal
        // of its sheet, as one queued while the removal ran, and leaves nothing to withdraw. One whose
        // record alone is missing still withdraws, since the store still holds the sheet.
        if ($this->withdraws() && $last === null && $store->recorded($sheet) === null) {
            return null;
        }

        $content = $this->content($container);
        $digest = hash('sha256', $content);

        if (! $this->force
            && $last !== null
            && $last['digest'] === $digest
            && $last['withdrawn'] === $this->withdraws()
            && $last['refused_at'] === null
            && ($this->withdraws() || $now->getTimestamp() - $last['published_at']->getTimestamp() < self::RENEW_AFTER_SECONDS)
            && $store->recorded($sheet) === $last['sequence']) {
            return null;
        }

        [$key, $nextKey] = SigningKeys::fromConfig($config);
        $days = $config->get('frontline-api.sheets.expires_after_days');
        $days = is_int($days) && $days >= 3 && $days <= 7 ? $days : self::LIFETIME_DAYS;
        // A day of the lifetime counts 24 hours: the gateway bounds the lifetime in seconds, and a
        // calendar day in a time zone with daylight saving time lasts 23 or 25 of them at a change.
        $expiresAt = $this->expiresAt($now, $now->utc()->addDays($days), $last);
        $this->refuseOversized(new SheetHeader($store->product, $store->environment, SheetValue::LARGEST_INTEGER, $now, $expiresAt), $content, $key, $nextKey);
        $this->refuseMisplacedCopy($config, $filesystems, $store, $sheet);
        $entered = $inFlight->enter();

        try {
            $next = $sequence->next($store->product, $store->environment);
            $reported = $this->highestReported($store);

            if ($reported !== null && $next <= $reported[1]) {
                throw SequenceBelowGateways::reported($sheet, $next, $reported[0], $reported[1]);
            }

            if ($this->storeHolds($store, $sheet, $next)) {
                throw StoreNotUsable::holdsNewer($sheet, $next);
            }

            $payload = $this->payload(new SheetHeader($store->product, $store->environment, $next, $now, $expiresAt), $content);
            $envelope = Envelope::sign($this->payloadType(), $payload, $key, $nextKey)->toJson();
            $this->refuseUnlessHolding($lock, $sheet);
            $entered = $inFlight->extend($entered);
            $this->copy($config, $filesystems, $store, $sheet, $envelope);

            if (! $store->publish($sheet, $next, $envelope)) {
                throw StoreNotUsable::holdsNewer($sheet, $next);
            }

            $published->record($store->product, $store->environment, $sheet, $next, $digest, $now, $expiresAt, $this->withdraws(), $this->keyCount());

            return new PublishedSheet($sheet, $next, strlen($envelope));
        } finally {
            $inFlight->leave($entered);
        }
    }

    /**
     * Stops a publication whose lock is no longer its own before it writes the sheet anywhere.
     * Another publication of the sheet may then have read newer content and taken a sequence
     * before this one took its own, and the higher sequence would carry the older content over the
     * newer. While the lock is still its own, no other publication of the sheet has read its
     * content since this one did, so every later sequence belongs to newer content, and the store
     * refuses a lower one. A sequence taken and left unused leaves a gap, which every sheet has
     * already, since the sheets and the heartbeat of a product in an environment share one counter.
     *
     * A lock that is still its own is extended here for another LOCK_SECONDS where the cache store
     * can extend a lock, so the copy and the store are written while no other publication of the
     * sheet can take it.
     */
    private function refuseUnlessHolding(LockContract $lock, string $sheet): void
    {
        if (LockOwnership::lost($lock, self::LOCK_SECONDS)) {
            throw new RuntimeException('The sheet "'.$sheet.'" was not published: its lock, held for at most '.self::LOCK_SECONDS.' seconds, ran out, or the default cache store lost it, and another publication of the sheet may have gone out with newer content since. The next publication of the sheet sends what changed.');
        }
    }

    /**
     * Whether the store's index records the sheet under the sequence or a higher one, read before
     * the copy, so that a sheet the store would refuse leaves the copy as it is. An index that
     * cannot be read answers no: the copy still goes first, and the store refuses such a sheet
     * itself.
     */
    private function storeHolds(SheetStore $store, string $sheet, int $sequence): bool
    {
        try {
            $recorded = $store->recorded($sheet);
        } catch (Throwable) {
            return false;
        }

        return $recorded !== null && $recorded >= $sequence;
    }

    /**
     * Writes the envelope to the object storage before the store, under the path the gateways read
     * it from: `frontline/v1/<product>/<environment>/sheets/` and `product.json`, `keys.json` or
     * `keys/<tenant>.json`. A gateway that starts while the store is down then never finds a copy
     * older than the store's sheet, and a copy the disk does not take stops the publication.
     */
    private function copy(Repository $config, FilesystemFactory $filesystems, SheetStore $store, string $sheet, string $envelope): void
    {
        $path = $this->copyPath($store, $sheet);

        if (! $this->copies($config, $filesystems)->put($path, $envelope)) {
            throw StoreNotUsable::copyRefused($this->disk($config), $path);
        }
    }

    /**
     * Refuses a disk that would write the copy under another key than the gateways read: an s3 disk
     * puts its `root` and its `prefix` before every path, the prefix of a scoped disk over it
     * included, while the gateways list `frontline/v1/<product>/<environment>/sheets/` from the top
     * of their bucket. It runs before the sheet takes a sequence, so a refused sheet leaves the
     * store, the disk and the sequence as they were.
     */
    private function refuseMisplacedCopy(Repository $config, FilesystemFactory $filesystems, SheetStore $store, string $sheet): void
    {
        $copies = $this->copies($config, $filesystems);
        $path = $this->copyPath($store, $sheet);

        if ($copies instanceof FilesystemAdapter && ($copies->getConfig()['driver'] ?? null) === 's3' && $copies->path($path) !== $path) {
            throw StoreNotUsable::copyMisplaced($this->disk($config), $copies->path($path), $path);
        }
    }

    /**
     * The disk the copies go to. A disk without a driver in config/filesystems.php is refused with
     * the setting that names it; one with a driver Laravel does not know keeps Laravel's own
     * refusal, and one set while the application runs, as Storage::fake() sets one, needs no entry.
     *
     * @throws StoreNotUsable
     */
    private function copies(Repository $config, FilesystemFactory $filesystems): Filesystem
    {
        $disk = $this->disk($config);

        try {
            return $filesystems->disk($disk);
        } catch (InvalidArgumentException $exception) {
            $driver = $config->get('filesystems.disks.'.$disk.'.driver');

            throw is_string($driver) && $driver !== '' ? $exception : StoreNotUsable::undefinedDisk($disk, $exception);
        }
    }

    private function disk(Repository $config): string
    {
        $disk = $config->get('frontline-api.copies.disk');

        return is_string($disk) && $disk !== '' ? $disk : self::DEFAULT_COPIES_DISK;
    }

    private function copyPath(SheetStore $store, string $sheet): string
    {
        return 'frontline/v1/'.$store->product.'/'.$store->environment.'/sheets/'.(str_starts_with($sheet, 'keys:') ? 'keys/'.substr($sheet, 5) : $sheet).'.json';
    }
}
