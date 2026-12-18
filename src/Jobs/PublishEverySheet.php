<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Jobs;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Foundation\Queue\Queueable;
use Pushery\FrontlineApi\Contracts\KeySource;
use Pushery\FrontlineApi\Jobs\Concerns\EndsItsUniqueLock;
use Pushery\FrontlineApi\Keys\KeyScope;
use Pushery\FrontlineApi\Sheets\PublishedSheets;
use Pushery\FrontlineApi\Sheets\SheetStore;
use Throwable;

/**
 * The net under the events: it queues the publication of the product sheet and of the key sheet of
 * every scope, one job per sheet. A sheet whose content has not changed stays as it is, so the net
 * catches what a lost event left behind, and a key whose `not_after` passed, without a new sequence
 * for an unchanged sheet. A key sheet on record whose scope the key source no longer names is
 * withdrawn. Last it queues the heartbeat over the sheets. The package runs it every minute.
 *
 * Each job is queued on its own. Under the `sync` driver a job runs as it is queued, inside the
 * net, and a sheet that fails there keeps neither the sheets after it nor the heartbeat from going
 * out: the net goes on, reports each later failure and fails with the first. A key source that is
 * not registered or cannot name its scopes is kept the same way, under any driver: the run queues
 * no key sheet after the failure and no withdrawal, since every key sheet on record would then
 * count as one whose scope is gone, and the heartbeat still goes out.
 */
final class PublishEverySheet implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use EndsItsUniqueLock;
    use Queueable;

    public function handle(Container $container, Repository $config, RedisFactory $redis, PublishedSheets $published, ExceptionHandler $exceptions): void
    {
        $store = SheetStore::fromConfig($config, $redis);
        $failures = [];
        $this->queueAndKeepFailure(static fn (): PendingDispatch => PublishRuleSheet::dispatch(), $failures);

        try {
            // The key source is resolved here rather than injected, so that one the application has
            // not registered fails like one that cannot name its scopes, after the product sheet.
            $this->queueKeySheetsAndWithdrawals($container->make(KeySource::class), $store, $published, $failures);
        } catch (Throwable $failure) {
            $failures[] = $failure;
        }

        $this->queueAndKeepFailure(static fn (): PendingDispatch => PublishHeartbeat::dispatch(), $failures);

        foreach (array_slice($failures, 1) as $failure) {
            $exceptions->report($failure);
        }

        if ($failures !== []) {
            throw $failures[0];
        }
    }

    /**
     * Queues the key sheet of every scope the key source names, then the withdrawal of every key
     * sheet on record whose scope it no longer names. A key source that cannot name its scopes
     * throws before any withdrawal is queued, since every key sheet on record would then count as
     * one whose scope is gone.
     *
     * @param  list<Throwable>  $failures
     */
    private function queueKeySheetsAndWithdrawals(KeySource $keys, SheetStore $store, PublishedSheets $published, array &$failures): void
    {
        $named = [];

        foreach ($keys->scopes() as $scope) {
            $this->queueAndKeepFailure(static fn (): PendingDispatch => PublishKeySheet::dispatch($scope), $failures);
            $named[] = $scope->sheetName();
        }

        foreach ($published->published($store->product, $store->environment) as $sheet) {
            $scope = SheetStore::keyScopeOf($sheet['name']);

            if ($scope instanceof KeyScope && ! in_array($sheet['name'], $named, true)) {
                $this->queueAndKeepFailure(static fn (): PendingDispatch => WithdrawKeySheet::dispatch($scope), $failures);
            }
        }
    }

    /**
     * Queues a job and keeps what it throws, which under the `sync` driver is the failure of the
     * job itself.
     *
     * @param  Closure(): PendingDispatch  $dispatch
     * @param  list<Throwable>  $failures
     */
    private function queueAndKeepFailure(Closure $dispatch, array &$failures): void
    {
        try {
            // The pending dispatch queues the job once it is discarded, at the end of this statement.
            $dispatch();
        } catch (Throwable $failure) {
            $failures[] = $failure;
        }
    }
}
