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
use Override;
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
 * and later know. Counts older than `frontline-api.meter.retention_days` are pruned.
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
    use MassPrunable;
    use Replaceable;
    use StoresTimesInUtc;

    /**
     * The days a count is kept while the config names no other number.
     */
    public const int DEFAULT_RETENTION_DAYS = 90;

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
     * Every count of a minute that began before the retention, counted back from now.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::model()::query()->where('minute', '<', $this->fromDateTime(Date::now()->subDays($this->retentionDays())));
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return ['minute' => 'immutable_datetime', 'count' => 'integer'];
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
