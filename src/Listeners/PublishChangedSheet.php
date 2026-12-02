<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Listeners;

use Pushery\FrontlineApi\Events\KeysChanged;
use Pushery\FrontlineApi\Events\TiersChanged;
use Pushery\FrontlineApi\Jobs\PublishKeySheet;
use Pushery\FrontlineApi\Jobs\PublishRuleSheet;

/**
 * Queues the publication of the sheet an event changed: the key sheet of a scope, or the product
 * sheet. The job enters the queue once the transaction the event came from committed, so it reads
 * what that transaction wrote.
 */
final class PublishChangedSheet
{
    public function handle(KeysChanged|TiersChanged $event): void
    {
        ($event instanceof KeysChanged ? PublishKeySheet::dispatch($event->scope) : PublishRuleSheet::dispatch())->afterCommit();
    }
}
