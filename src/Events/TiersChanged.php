<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A tier or one of its limits changed. The package publishes the product sheet again, once the
 * transaction that dispatched the event committed.
 */
final readonly class TiersChanged
{
    use Dispatchable;
}
