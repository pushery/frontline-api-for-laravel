<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Support;

use Illuminate\Cache\Lock;
use Illuminate\Contracts\Cache\Lock as LockContract;
use RuntimeException;

/**
 * Whether a lock still belongs to the one that took it, extended in the same step where its store
 * can extend one.
 *
 * A lock ends after its seconds while the job that took it may still run, and a cache store can lose
 * one, as Redis does when it fails over before the lock reached its replica. Another job may hold it
 * by then. From Laravel 13.16 on, Laravel's locks are extended in one step of their store, and only
 * while they are still the caller's and have not ended. Before 13.16, and for a lock whose store
 * refuses to extend one, the owner is read instead: then a store that keeps the owner of a lock
 * past its end, as the array store does, answers that it is still held until another job takes it.
 * A lock of a store not built on Laravel's own locks cannot say whom it belongs to, and counts as
 * held.
 *
 * @internal
 */
final class LockOwnership
{
    /**
     * Whether the lock belongs to someone else or to nobody now: another job took it, the store lost
     * it, or its time ran out. A lock that is still the caller's is held for the given seconds from
     * now on where its store can extend it, so that what the caller writes next has them in full.
     */
    public static function lost(LockContract $lock, int $seconds): bool
    {
        if (! $lock instanceof Lock) {
            return false;
        }

        return ! (self::extended($lock, $seconds) ?? $lock->isOwnedByCurrentProcess());
    }

    /**
     * Holds the lock for the given seconds from now on and says whether it was still the caller's,
     * or null where the lock cannot be extended: Laravel's locks have refresh() from 13.16 on, and
     * a lock whose store cannot extend one refuses it with a RuntimeException. The lock is taken as
     * an object, since the method is not part of its class on every version of Laravel this
     * package supports.
     */
    private static function extended(object $lock, int $seconds): ?bool
    {
        try {
            return method_exists($lock, 'refresh') ? $lock->refresh($seconds) === true : null;
        } catch (RuntimeException) {
            return null;
        }
    }
}
