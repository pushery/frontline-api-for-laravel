<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Jobs;

use DateTimeImmutable;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Date;
use Pushery\FrontlineApi\Exceptions\SequenceBelowGateways;
use Pushery\FrontlineApi\Exceptions\SheetTooLarge;
use Pushery\FrontlineApi\Exceptions\StoreNotUsable;
use Pushery\FrontlineApi\Sheets\PublishedSheet;
use Pushery\FrontlineApi\Sheets\PublishedSheets;
use Pushery\FrontlineApi\Sheets\SheetHeader;
use Pushery\FrontlineApi\Sheets\SheetSequence;
use Pushery\FrontlineApi\Sheets\SheetStore;
use Pushery\FrontlineApi\Signing\Envelope;
use Pushery\FrontlineApi\Signing\PayloadType;
use Pushery\FrontlineApi\Signing\SigningKey;
use Pushery\FrontlineApi\Signing\SigningKeys;
use Pushery\FrontlineApi\Status\GatewayReport;
use Pushery\FrontlineApi\Support\SheetValue;
use RuntimeException;
use Throwable;

/**
 * The way every sheet the package publishes goes: under the lock of the sheet, from building its
 * content to announcing it, the job leaves a sheet alone while the store holds it unchanged and its
 * renewal is not due. Otherwise it takes the next sequence, signs the payload in an envelope, writes
 * the envelope to the object storage and then to the store, which announces it, and records what
 * went out.
 *
 * A sheet whose envelope would hold more bytes than a gateway loads is refused before it takes a
 * sequence, and the record of the sheet in effect notes the refusal.
 *
 * The lock keeps two publications of one sheet from overtaking each other. A sheet whose content
 * has not changed goes out again once 20 hours have passed, well inside the day after which the
 * gateways expect a new sequence, and at once when the store lost it. A sheet that withdraws a scope
 * is not renewed, and once it has expired it is removed from the store, its index, the object
 * storage and the record.
 *
 * @phpstan-type Published array{name: string, sequence: int, digest: string, published_at: DateTimeImmutable, expires_at: DateTimeImmutable, withdrawn: bool, key_count: int|null, refused_at: DateTimeImmutable|null, refused_reason: string|null}
 */
abstract class PublishesSheet implements ShouldQueue
{
    use Queueable;

    /**
     * How long an unchanged sheet stands before it is published again under a new sequence.
     */
    public const int RENEW_AFTER_SECONDS = 72000;

    /**
     * How long the lock of a sheet is held at most, in seconds.
     */
    private const int LOCK_SECONDS = 60;

    /**
     * The days a sheet counts while the config names no lifetime from 3 to 7 days: the protocol
     * allows at most 7, and a sheet of 3 days, renewed after 20 hours, stays clear of the alarm
     * the gateways raise for a sheet that expires within 48 hours.
     */
    private const int LIFETIME_DAYS = 7;

    /**
     * Publish also while the store holds the sheet unchanged, as the way back from a damaged sheet.
     */
    public bool $force = false;

    /**
     * How long a publication waits for the lock of the sheet another one holds, in seconds.
     */
    public int $waitSeconds = 60;

    /**
     * Publishes the sheet, and returns what went out, or null when nothing did: the sheet stood
     * unchanged, or a withdrawn sheet had expired and was removed.
     */
    public function handle(Repository $config, SheetSequence $sequence, PublishedSheets $published, CacheFactory $cache, RedisFactory $redis, FilesystemFactory $filesystems, Container $container): ?PublishedSheet
    {
        $locks = $cache->store()->getStore();

        if (! $locks instanceof LockProvider) {
            throw new RuntimeException('The default cache store cannot hold a lock, and publishing a sheet takes one. Use a store that can, such as redis or database.');
        }

        $store = SheetStore::fromConfig($config, $redis);
        $sheet = $this->sheet();
        $result = $locks->lock('frontline-api:publish:'.$store->namespace.$sheet, self::LOCK_SECONDS)->block(
            $this->waitSeconds,
            fn (): ?PublishedSheet => $this->publish($config, $sequence, $published, $store, $sheet, $filesystems, $container),
        );

        return $result instanceof PublishedSheet ? $result : null;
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
     * Publishes the sheet under its lock. A sheet larger than a gateway loads, or one whose
     * sequence is not above the highest a gateway reports, leaves a note on the record of the
     * sheet in effect, which the health check `sheets` reports, and the job fails.
     *
     * @throws SheetTooLarge
     * @throws SequenceBelowGateways
     */
    private function publish(Repository $config, SheetSequence $sequence, PublishedSheets $published, SheetStore $store, string $sheet, FilesystemFactory $filesystems, Container $container): ?PublishedSheet
    {
        try {
            return $this->publishUnderLock($config, $sequence, $published, $store, $sheet, $filesystems, $container);
        } catch (SheetTooLarge|SequenceBelowGateways $refused) {
            $published->refuse($store->product, $store->environment, $sheet, $refused->getMessage(), Date::now());

            throw $refused;
        }
    }

    private function publishUnderLock(Repository $config, SheetSequence $sequence, PublishedSheets $published, SheetStore $store, string $sheet, FilesystemFactory $filesystems, Container $container): ?PublishedSheet
    {
        $now = Date::now()->toImmutable();
        $last = $published->last($store->product, $store->environment, $sheet);

        if ($this->withdraws() && $last !== null && $last['withdrawn'] && $last['expires_at']->getTimestamp() <= $now->getTimestamp()) {
            $store->withdraw($sheet);
            // The answer is not read: the sheet has expired, and a gateway trusts no expired copy, so a
            // copy the disk keeps changes nothing.
            $filesystems->disk($this->disk($config))->delete($this->copyPath($store, $sheet));
            $published->forget($store->product, $store->environment, $sheet);

            return null;
        }

        $content = $this->content($container);
        $digest = hash('sha256', $content);

        if (! $this->force
            && $last !== null
            && $last['digest'] === $digest
            && $last['withdrawn'] === $this->withdraws()
            && ($this->withdraws() || $now->getTimestamp() - $last['published_at']->getTimestamp() < self::RENEW_AFTER_SECONDS)
            && $store->recorded($sheet) === $last['sequence']) {
            return null;
        }

        [$key, $nextKey] = SigningKeys::fromConfig($config);
        $days = $config->get('frontline-api.sheets.expires_after_days');
        $days = is_int($days) && $days >= 3 && $days <= 7 ? $days : self::LIFETIME_DAYS;
        $expiresAt = $this->expiresAt($now, $now->addDays($days), $last);
        $this->refuseOversized(new SheetHeader($store->product, $store->environment, SheetValue::LARGEST_INTEGER, $now, $expiresAt), $content, $key, $nextKey);
        $this->refuseMisplacedCopy($config, $filesystems, $store, $sheet);
        $next = $sequence->next($store->product, $store->environment);
        $reported = $this->highestReported($store);

        if ($reported !== null && $next <= $reported[1]) {
            throw SequenceBelowGateways::reported($sheet, $next, $reported[0], $reported[1]);
        }

        $payload = $this->payload(new SheetHeader($store->product, $store->environment, $next, $now, $expiresAt), $content);
        $envelope = Envelope::sign($this->payloadType(), $payload, $key, $nextKey)->toJson();
        $this->copy($config, $filesystems, $store, $sheet, $envelope);

        if (! $store->publish($sheet, $next, $envelope)) {
            throw StoreNotUsable::holdsNewer($sheet, $next);
        }

        $published->record($store->product, $store->environment, $sheet, $next, $digest, $now, $expiresAt, $this->withdraws(), $this->keyCount());

        return new PublishedSheet($sheet, $next, strlen($envelope));
    }

    /**
     * The gateway of the product that reports the highest sequence, of the product sheet or of the
     * heartbeat it holds, with that sequence, or null while none reports one. A report that cannot
     * be read stops nothing: the store's index still refuses a sheet below its own, and a store
     * that cannot be reached still gets the copy first.
     *
     * @return array{string, int}|null
     */
    private function highestReported(SheetStore $store): ?array
    {
        try {
            $reports = $store->reports();
        } catch (Throwable) {
            return null;
        }

        $highest = null;

        foreach ($reports as $gateway => $json) {
            $report = GatewayReport::read((string) $gateway, $json, $store->product, $store->environment);
            $sequence = max($report->productSheet ?? 0, $report->heartbeat ?? 0);

            if ($sequence > ($highest[1] ?? 0)) {
                $highest = [(string) $gateway, $sequence];
            }
        }

        return $highest;
    }

    /**
     * Writes the envelope to the object storage before the store, under the path the gateways read
     * it from: `frontline/v1/<product>/<environment>/sheets/` and `product.json`, `keys.json` or
     * `keys/<tenant>.json`. A gateway that starts while the store is down then never finds a copy
     * older than the store's sheet, and a copy the disk does not take stops the publication.
     */
    private function copy(Repository $config, FilesystemFactory $filesystems, SheetStore $store, string $sheet, string $envelope): void
    {
        $disk = $this->disk($config);
        $path = $this->copyPath($store, $sheet);

        if (! $filesystems->disk($disk)->put($path, $envelope)) {
            throw StoreNotUsable::copyRefused($disk, $path);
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
        $disk = $this->disk($config);
        $copies = $filesystems->disk($disk);
        $path = $this->copyPath($store, $sheet);

        if ($copies instanceof FilesystemAdapter && ($copies->getConfig()['driver'] ?? null) === 's3' && $copies->path($path) !== $path) {
            throw StoreNotUsable::copyMisplaced($disk, $copies->path($path), $path);
        }
    }

    private function disk(Repository $config): string
    {
        $disk = $config->get('frontline-api.copies.disk');

        return is_string($disk) && $disk !== '' ? $disk : 'frontline';
    }

    private function copyPath(SheetStore $store, string $sheet): string
    {
        return 'frontline/v1/'.$store->product.'/'.$store->environment.'/sheets/'.(str_starts_with($sheet, 'keys:') ? 'keys/'.substr($sheet, 5) : $sheet).'.json';
    }
}
