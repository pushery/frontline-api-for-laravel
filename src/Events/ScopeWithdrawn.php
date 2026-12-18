<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Events;

use Pushery\FrontlineApi\Keys\KeyScope;

/**
 * The package withdrew the scope: its key sheet went out without keys under a new sequence, so from
 * then on the gateways know none of its keys, and the meter counts every request of those keys
 * without key and key sheet. The withdrawal dispatches the event once that sheet has gone out, and
 * again whenever it goes out anew, as under `frontline:publish --force` or after the store lost it,
 * so a listener may run more than once for a scope. Forgetting the counts the scope gathered until
 * the withdrawal, and the keys of the scope the meter recorded as authenticated, is such a listener:
 *
 * ```php
 * Event::listen(function (ScopeWithdrawn $event): void {
 *     do {
 *         $deleted = MeterCount::forgetScope($event->scope);
 *     } while ($deleted > 0);
 * });
 * ```
 *
 * An exception a listener throws is reported and leaves the withdrawal as it went out, and the event
 * does not come again for it. A listener class that implements ShouldQueue runs as a job of its own,
 * with the retries of its queue.
 */
final readonly class ScopeWithdrawn
{
    public function __construct(public KeyScope $scope) {}
}
