<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Jobs\Concerns;

use Illuminate\Contracts\Queue\ShouldBeUnique;

/**
 * A unique job whose lock ends on its own.
 *
 * Laravel takes the unique lock when the job is queued and releases it when a worker starts the
 * job. A queued job that never starts, because `queue:clear` removed it or the queue's Redis
 * database was flushed while the cache kept its keys, keeps the lock until the lock ends: without
 * an end that is never on Redis and a day on the database store, and every dispatch of the job in
 * between is skipped, the scheduler's included. With an end, the first dispatch after it queues
 * the job again.
 *
 * A second job for the same work changes nothing: a sheet is published under a lock of its own
 * and left alone while it is unchanged, the heartbeat under a lock of its own and left out while
 * another holds it, and the meter is read under a row lock.
 *
 * @phpstan-require-implements ShouldBeUnique
 */
trait EndsItsUniqueLock
{
    /**
     * The seconds the unique lock of the job holds at most.
     */
    public const int UNIQUE_LOCK_SECONDS = 300;

    /**
     * The seconds after which Laravel releases the unique lock of the job, whether a worker started
     * the job or not.
     */
    public function uniqueFor(): int
    {
        return self::UNIQUE_LOCK_SECONDS;
    }
}
