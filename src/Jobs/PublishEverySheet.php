<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Jobs;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Foundation\Queue\Queueable;
use Pushery\FrontlineApi\Contracts\KeySource;
use Pushery\FrontlineApi\Jobs\Concerns\EndsItsUniqueLock;
use Pushery\FrontlineApi\Keys\KeyScope;
use Pushery\FrontlineApi\Sheets\PublishedSheets;
use Pushery\FrontlineApi\Sheets\SheetStore;

/**
 * The net under the events: it queues the publication of the product sheet and of the key sheet of
 * every scope, one job per sheet. A sheet whose content has not changed stays as it is, so the net
 * catches what a lost event left behind, and a key whose `not_after` passed, without a new sequence
 * for an unchanged sheet. A key sheet on record whose scope the key source no longer names is
 * withdrawn. Last it queues the heartbeat over the sheets. The package runs it every minute.
 */
final class PublishEverySheet implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use EndsItsUniqueLock;
    use Queueable;

    public function handle(KeySource $keys, Repository $config, RedisFactory $redis, PublishedSheets $published): void
    {
        $store = SheetStore::fromConfig($config, $redis);
        $named = [];
        PublishRuleSheet::dispatch();

        foreach ($keys->scopes() as $scope) {
            PublishKeySheet::dispatch($scope);
            $named[] = SheetStore::keySheetName($scope);
        }

        foreach ($published->published($store->product, $store->environment) as $sheet) {
            $scope = SheetStore::keyScopeOf($sheet['name']);

            if ($scope instanceof KeyScope && ! in_array($sheet['name'], $named, true)) {
                WithdrawKeySheet::dispatch($scope);
            }
        }

        PublishHeartbeat::dispatch();
    }
}
