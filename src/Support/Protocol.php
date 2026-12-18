<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Support;

/**
 * The version of the protocol the package writes and reads.
 *
 * The product sheet, the key sheets and the heartbeat carry it, and a meter batch or a gateway's
 * report in another version is refused. All of them take it from here, so the package moves to a
 * new version in one step.
 *
 * @internal
 */
final class Protocol
{
    public const int VERSION = 1;
}
