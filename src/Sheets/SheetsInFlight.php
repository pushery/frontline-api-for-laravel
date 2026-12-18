<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Sheets;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * The sheets whose publication has begun and not yet ended, counted so that the heartbeat names
 * every sheet published under a lower sequence than its own.
 *
 * A gateway compares the heartbeat with the sheets it holds unless one of them has a higher
 * sequence than the heartbeat, since one counter orders sheets and heartbeats alike. A sheet takes
 * its sequence first and writes its copy, the store and its record after that, so a heartbeat that
 * took a later sequence in between and read the records before the sheet's record would name the
 * sheet's old sequence, while a gateway that holds the new one counts a difference that is none.
 * So a sheet enters before it takes its sequence and leaves once its publication has ended, recorded
 * or failed, and the heartbeat, after it took its own sequence, waits until every sheet that entered
 * before has left.
 *
 * The count lives in the default cache store, one counter for each second of the clock a sheet
 * entered in, kept for two minutes. The heartbeat looks at the seconds from 65 seconds before its
 * own up to 5 seconds after it: a publication holds the lock of its sheet for a minute at most
 * before it extends the lock right ahead of its writes, which counts it anew, and the clocks of two
 * servers may differ by 5 seconds. A sheet counted longer ago is no longer waited for. The count is
 * an aid, never a condition: a cache store that fails stops no publication, and the heartbeat then
 * goes out as it would without the count.
 *
 * @internal
 */
final readonly class SheetsInFlight
{
    /**
     * How long a sheet is waited for after it was counted, in seconds: the longest a publication
     * holds the lock of its sheet before it extends it or ends.
     */
    private const int FLIGHT_SECONDS = 60;

    /**
     * How far the clocks of two servers may differ, in seconds.
     */
    private const int CLOCK_SKEW_SECONDS = 5;

    /**
     * How long a counter is kept, in seconds, longer than any sheet counted in it is waited for.
     */
    private const int COUNTER_SECONDS = 120;

    /**
     * How long the wait sleeps between two looks at the count, in milliseconds.
     */
    private const int LOOK_MILLISECONDS = 100;

    /**
     * @param  string  $namespace  the part every name of the product and environment starts with in
     *                             the store, which keeps the counts of two products apart
     */
    public function __construct(private Repository $cache, private string $namespace) {}

    /**
     * Counts a sheet in flight, and returns the second it was counted under, or null where the
     * cache store did not take it.
     */
    public function enter(): ?int
    {
        $second = Date::now()->getTimestamp();

        try {
            $this->cache->add($this->key($second), 0, self::COUNTER_SECONDS);

            return $this->cache->increment($this->key($second)) === false ? null : $second;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Counts a sheet in flight anew under the current second once its publication extended its
     * lock, and ends its count under the given second, so that the heartbeat waits for it as long
     * as the extended lock holds. Returns the second it is counted under now, or null where the
     * cache store did not take it.
     */
    public function extend(?int $second): ?int
    {
        $extended = $this->enter();
        $this->leave($second);

        return $extended;
    }

    /**
     * Ends the count of a sheet that enter() or extend() counted under the given second.
     */
    public function leave(?int $second): void
    {
        if ($second === null) {
            return;
        }

        try {
            $left = $this->cache->decrement($this->key($second));

            // A counter whose two minutes ended before the sheet left comes back below zero, and is
            // removed.
            if (is_int($left) && $left < 0) {
                $this->cache->forget($this->key($second));
            }
        } catch (Throwable) {
            // The counter ends on its own after its two minutes.
        }
    }

    /**
     * Waits until no sheet counted from 65 seconds before this call up to 5 seconds after it is in
     * flight any more, at most the given seconds, and says whether none is.
     */
    public function await(int $seconds): bool
    {
        $now = Date::now()->getTimestamp();
        $keys = array_map($this->key(...), range($now - self::FLIGHT_SECONDS - self::CLOCK_SKEW_SECONDS, $now + self::CLOCK_SKEW_SECONDS));

        while ($this->counted($keys)) {
            if (Date::now()->getTimestamp() >= $now + $seconds) {
                return false;
            }

            Sleep::for(self::LOOK_MILLISECONDS)->milliseconds();
        }

        return true;
    }

    /**
     * Whether a counter under one of the keys counts a sheet. A count that cannot be read counts
     * none.
     *
     * @param  list<string>  $keys
     */
    private function counted(array $keys): bool
    {
        try {
            $counts = $this->cache->getMultiple($keys);
        } catch (Throwable) {
            return false;
        }

        foreach ($counts as $count) {
            if (is_numeric($count) && (int) $count > 0) {
                return true;
            }
        }

        return false;
    }

    private function key(int $second): string
    {
        return 'frontline-api:in-flight:'.$this->namespace.$second;
    }
}
