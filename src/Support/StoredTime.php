<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Support;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Connection;

/**
 * A moment in a dateTimeTz column of the package, written and read through the query builder.
 *
 * PostgreSQL reads a time without an offset in the session's zone, so there the offset is written
 * along. MySQL's DATETIME and SQLite keep the reading as written, so there the moment is written in
 * UTC, and a reading without an offset is read back in UTC, whatever zone the application runs in.
 *
 * @internal
 */
final class StoredTime
{
    public static function of(Connection $connection, DateTimeInterface $moment): string
    {
        $utc = DateTimeImmutable::createFromInterface($moment)->setTimezone(new DateTimeZone('UTC'));

        return $utc->format($connection->getDriverName() === 'pgsql' ? 'Y-m-d H:i:sP' : 'Y-m-d H:i:s');
    }

    public static function read(string $stored): DateTimeImmutable
    {
        return new DateTimeImmutable($stored, new DateTimeZone('UTC'));
    }
}
