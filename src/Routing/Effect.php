<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Routing;

/**
 * What a request to a route does: read, write or delete. The gateway counts writes and deletes
 * against a key's write budget.
 */
enum Effect: string
{
    case Read = 'read';
    case Write = 'write';
    case Delete = 'delete';
}
