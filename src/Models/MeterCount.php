<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Models;

use DateTimeImmutable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use Override;
use Pushery\FrontlineApi\Keys\KeyScope;
use Pushery\FrontlineApi\Models\Concerns\Replaceable;
use Pushery\FrontlineApi\Models\Concerns\StoresTimesInUtc;

/**
 * How many requests the gateways counted for one minute, one key sheet, one key, one route, one
 * operation of a route that declares operations, and one outcome, with the status class and the
 * duration bucket of a forwarded request and the reason of a request the gateway would have refused.
 *
 * A value the gateway reports as missing is stored as an empty string. The nine columns together
 * identify a row, and in a unique index MySQL and SQLite count two rows with NULL as different
 * rows, and so does PostgreSQL unless the index says `NULLS NOT DISTINCT`, which only version 15
 * and later know. Counts older than `frontline-api.meter.retention_days` are pruned, and with them
 * each key the meter job recorded as authenticated whose latest proof is older.
 *
 * @property DateTimeImmutable $minute
 * @property string $sheet
 * @property string $key_id
 * @property string $route
 * @property string $operation
 * @property string $outcome
 * @property string $status_class
 * @property string $duration
 * @property string $reason
 * @property int $count
 */
class MeterCount extends Model
{
    use MassPrunable {
        pruneAll as private pruneTheCounts;
    }
    use Replaceable;
    use StoresTimesInUtc;

    /**
     * The days a count is kept while the config names no other number.
     */
    public const int DEFAULT_RETENTION_DAYS = 90;

    /**
     * The counts `forgetScope()` deletes in one call while the caller names no other number.
     */
    public const int DEFAULT_FORGET_ROWS = 1000;

    /**
     * How often a portion of `forgetScope()` runs in all when it loses a deadlock against the meter
     * job.
     */
    private const int ATTEMPTS_AGAINST_A_DEADLOCK = 3;

    /**
     * @var bool
     */
    public $timestamps = false;

    /**
     * @var string
     */
    protected $table = 'frontline_meter_counts';

    /**
     * @var list<string>
     */
    protected $fillable = ['minute', 'sheet', 'key_id', 'route', 'operation', 'outcome', 'status_class', 'duration', 'reason', 'count'];

    /**
     * Deletes up to the given number of rows that name the key sheet of the scope, and returns how
     * many it deleted: first the counts the gateways reported under the sheet, then, once none is
     * left, the keys of the sheet the meter job recorded as authenticated. Called until it returns 0,
     * it forgets the scope, as when an application deletes a tenant, in statements that each stay
     * short. A count without a key sheet names no scope and stays until the retention prunes it.
     *
     * Until the package withdraws the scope, the meter job still writes under its sheet, and a
     * portion and a round of the job can lock the same rows in opposite orders. The engine then
     * ends one of the two with a deadlock, and a portion that lost runs again, up to three times in
     * all. Inside a transaction of the caller the engine has rolled back that whole transaction, so
     * there the deadlock reaches the caller as a `DeadlockException`.
     */
    public static function forgetScope(KeyScope $scope, int $rows = self::DEFAULT_FORGET_ROWS): int
    {
        if ($rows < 1) {
            throw new InvalidArgumentException('Counts are forgotten at least 1 row at a time, not '.$rows.'.');
        }

        $counts = static::model()::query()->where('sheet', $scope->sheetName())->limit($rows)->toBase();
        $connection = $counts->getConnection();

        return $connection->transaction(static function () use ($counts, $connection, $scope, $rows): int {
            $deleted = $counts->delete();

            return $deleted < $rows
                ? $deleted + $connection->table('frontline_meter_keys')->where('sheet', $scope->sheetName())->limit($rows - $deleted)->delete()
                : $deleted;
        }, self::ATTEMPTS_AGAINST_A_DEADLOCK);
    }

    /**
     * Every count of a minute that began before the retention, counted back from now.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::model()::query()->where('minute', '<', $this->fromDateTime($this->horizon()));
    }

    /**
     * Prunes every count of a minute that began before the retention, then every key the meter job
     * recorded as authenticated whose latest proof is older, each in statements of up to the given
     * number of rows, and returns how many counts it pruned.
     *
     * A key keeps its proof for as long as a count of the minute that proved it would stay. Once the
     * proof is pruned, the job counts the requests of the key without key and sheet again until one
     * of them shows the key authenticated.
     */
    public function pruneAll(int $chunkSize = 1000): int
    {
        $pruned = $this->pruneTheCounts($chunkSize);
        $proofs = $this->getConnection()->table('frontline_meter_keys')
            ->where('proven_at', '<', $this->fromDateTime($this->horizon()))
            ->limit($chunkSize);

        do {
            $deleted = $proofs->delete();
        } while ($deleted > 0);

        return $pruned;
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return ['minute' => 'immutable_datetime', 'count' => 'integer'];
    }

    /**
     * The start of the retention, counted back from now in days of 24 hours, whatever time zone the
     * application runs in.
     */
    private function horizon(): DateTimeImmutable
    {
        return Date::now('UTC')->subDays($this->retentionDays())->toDateTimeImmutable();
    }

    private function retentionDays(): int
    {
        $container = Container::getInstance();
        $days = $container->bound(Repository::class)
            ? $container->make(Repository::class)->get('frontline-api.meter.retention_days')
            : null;

        return is_int($days) && $days >= 1 ? $days : self::DEFAULT_RETENTION_DAYS;
    }
}
