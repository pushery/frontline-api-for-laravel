<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Models\Concerns;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Override;
use Pushery\FrontlineApi\Support\StoredTime;

/**
 * The times of a model as moments in UTC, the way the package's tables keep them.
 *
 * Eloquent writes a time as the reading of the zone it carries and reads a time without an offset
 * in the application's zone. MySQL's DATETIME and SQLite keep no offset, and the package writes its
 * times there in UTC whatever zone the application runs in, so the model reads and writes them in
 * UTC as well. A timestamptz column takes its instant from the offset of what is written, so on
 * PostgreSQL a time is written with its offset.
 *
 * @phpstan-require-extends Model
 */
trait StoresTimesInUtc
{
    #[Override]
    public function getDateFormat(): string
    {
        return $this->getConnection()->getDriverName() === 'pgsql' ? 'Y-m-d H:i:sP' : parent::getDateFormat();
    }

    /**
     * A time as its moment in UTC, with a reading without an offset taken as one in UTC.
     *
     * @param  mixed  $value  a time the model is given or a column the database answered, which the driver types
     * @return Carbon
     */
    #[Override]
    protected function asDateTime(mixed $value)
    {
        $time = parent::asDateTime(is_string($value) ? StoredTime::read($value) : $value);

        return parent::asDateTime(DateTimeImmutable::createFromInterface($time)->setTimezone(new DateTimeZone('UTC')));
    }
}
