<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Pushery\FrontlineApi\Keys\KeyScope;

/**
 * A key of the scope was issued, changed or revoked, or a tenant of the scope changed its tier. The
 * package publishes the key sheet of the scope again, once the transaction that dispatched the event
 * committed.
 *
 * ```php
 * KeysChanged::dispatch(KeyScope::tenant($tenantPart));
 * ```
 */
final readonly class KeysChanged
{
    use Dispatchable;

    public function __construct(public KeyScope $scope) {}
}
