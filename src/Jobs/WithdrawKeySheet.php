<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Jobs;

use DateInterval;
use DateTimeImmutable;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Override;
use Pushery\FrontlineApi\Events\ScopeWithdrawn;
use Pushery\FrontlineApi\Jobs\Concerns\EndsItsUniqueLock;
use Pushery\FrontlineApi\Keys\KeyScope;
use Pushery\FrontlineApi\Sheets\KeySheet;
use Pushery\FrontlineApi\Sheets\PublishedSheet;
use Pushery\FrontlineApi\Sheets\PublishedSheets;
use Pushery\FrontlineApi\Sheets\SheetHeader;
use Pushery\FrontlineApi\Sheets\SheetSequence;
use Pushery\FrontlineApi\Signing\PayloadType;
use Throwable;

/**
 * Withdraws the key sheet of a scope the key source no longer names, such as the scope of a tenant
 * that was deleted. It publishes the scope's key sheet without keys under a new sequence, so from
 * then on every key of the scope is unknown to the gateways, as after any revocation. The empty
 * sheet lives as long as the last sheet of the scope would have, and at least ten minutes, and it is
 * not renewed. Once it has expired, the job removes it from the store, its index, the object storage
 * and the record, and the heartbeat no longer names it. A copy the disk does not remove keeps the
 * record, with the refusal noted, until a later run removes both. A withdrawal that runs once the
 * sheet is gone from the record and the index, as one queued while the removal ran, publishes
 * nothing.
 *
 * Each time the empty sheet goes out, the job dispatches ScopeWithdrawn with the scope.
 *
 * A scope that comes back gets its next sheet under the next sequence, above every sheet a gateway
 * holds.
 *
 * @phpstan-import-type Published from PublishesSheet
 */
final class WithdrawKeySheet extends PublishesSheet implements ShouldBeUniqueUntilProcessing
{
    use EndsItsUniqueLock;

    /**
     * The shortest lifetime of the empty sheet, in seconds.
     */
    public const int SHORTEST_LIFETIME_SECONDS = 600;

    public function __construct(public KeyScope $scope) {}

    /**
     * Withdraws the scope, and dispatches ScopeWithdrawn once the empty sheet has gone out, after the
     * lock of the sheet is released. A run that publishes nothing dispatches nothing. An exception a
     * listener throws is reported and does not fail the job: the sheet has gone out, and a retry would
     * find it unchanged and dispatch nothing.
     */
    #[Override]
    public function handle(Repository $config, SheetSequence $sequence, PublishedSheets $published, CacheFactory $cache, RedisFactory $redis, FilesystemFactory $filesystems, Container $container): ?PublishedSheet
    {
        $sheet = parent::handle($config, $sequence, $published, $cache, $redis, $filesystems, $container);

        if ($sheet instanceof PublishedSheet) {
            try {
                $container->make(Dispatcher::class)->dispatch(new ScopeWithdrawn($this->scope));
            } catch (Throwable $exception) {
                $container->make(ExceptionHandler::class)->report($exception);
            }
        }

        return $sheet;
    }

    public function uniqueId(): string
    {
        return 'withdraw:'.$this->scope->sheetName();
    }

    protected function sheet(): string
    {
        return $this->scope->sheetName();
    }

    protected function payloadType(): PayloadType
    {
        return PayloadType::KeySheet;
    }

    protected function content(Container $container): string
    {
        return KeySheet::keyList($this->scope, []);
    }

    protected function payload(SheetHeader $header, string $content): string
    {
        return KeySheet::assemble($header, $this->scope, $content);
    }

    #[Override]
    protected function withdraws(): bool
    {
        return true;
    }

    /**
     * The empty sheet lists no keys. Its envelope is a header and an empty list, far below what a
     * gateway loads, so it needs no bound of its own.
     */
    #[Override]
    protected function keyCount(): int
    {
        return 0;
    }

    /**
     * The end of the lifetime of the last sheet of the scope, and at least ten minutes after the
     * issue: by then the last sheet has expired in every gateway anyway.
     *
     * @param  Published|null  $last
     */
    #[Override]
    protected function expiresAt(DateTimeImmutable $issuedAt, DateTimeImmutable $lifetimeEnd, ?array $last): DateTimeImmutable
    {
        $shortest = $issuedAt->add(new DateInterval('PT'.self::SHORTEST_LIFETIME_SECONDS.'S'));
        $previous = $last['expires_at'] ?? null;

        return $previous !== null && $previous > $shortest ? $previous : $shortest;
    }
}
