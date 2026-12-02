<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Signing;

/**
 * The kinds of message the package signs for the gateway, by the media type an envelope names.
 *
 * @internal
 */
enum PayloadType: string
{
    case ProductSheet = 'application/vnd.frontline.product-sheet+json';
    case KeySheet = 'application/vnd.frontline.key-sheet+json';
    case Heartbeat = 'application/vnd.frontline.heartbeat+json';
}
