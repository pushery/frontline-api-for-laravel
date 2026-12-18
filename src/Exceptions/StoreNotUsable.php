<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Exceptions;

use InvalidArgumentException;
use Pushery\FrontlineApi\Sheets\SheetSequence;
use RuntimeException;

/**
 * The store the sheets are published to cannot take them as the gateway reads them.
 */
final class StoreNotUsable extends RuntimeException
{
    /**
     * The configuration names no store, or no product and environment to publish and count for, or
     * one of the two in another form than the protocol writes.
     */
    public static function notConfigured(): self
    {
        return new self('Nothing can be published or counted until frontline-api.store.connection (FRONTLINE_API_STORE_CONNECTION) names a Redis connection, frontline-api.product (FRONTLINE_API_PRODUCT) holds 2 to 10 letters a-z, and frontline-api.environment (FRONTLINE_API_ENVIRONMENT) is live or test.');
    }

    /**
     * The connection the configuration names for the store is not defined in config/database.php.
     */
    public static function undefinedConnection(string $connection): self
    {
        return new self('The Redis connection "'.$connection.'" that frontline-api.store.connection (FRONTLINE_API_STORE_CONNECTION) names is not defined under "redis" in config/database.php. Define it there, with "options.prefix" set to an empty string and "database" set to 0, or name a connection that is defined.');
    }

    /**
     * The connection the configuration names for the store reaches more than one server, as a
     * cluster or as a list of servers, and the gateways read the store from a single one.
     */
    public static function severalServers(string $connection): self
    {
        return new self('The Redis connection "'.$connection.'" that frontline-api.store.connection (FRONTLINE_API_STORE_CONNECTION) names reaches more than one server, as a cluster under "redis.clusters" or as a list of servers in config/database.php, and the gateways read the store from a single Redis or Valkey server. Define the connection under "redis" for that one server, with "options.prefix" set to an empty string and "database" set to 0.');
    }

    /**
     * The disk the configuration names for the copies has no driver in config/filesystems.php, so
     * no copy and therefore no sheet can go out.
     */
    public static function undefinedDisk(string $disk, InvalidArgumentException $previous): self
    {
        return new self('The disk "'.$disk.'" that frontline-api.copies.disk (FRONTLINE_API_COPIES_DISK) names has no driver in config/filesystems.php. Define it there, on the object storage the gateways read, or name a disk that is defined.', previous: $previous);
    }

    /**
     * The disk of the copies did not take a copy, so the sheet was not written to the store either.
     */
    public static function copyRefused(string $disk, string $path): self
    {
        return new self('The disk "'.$disk.'" did not take the copy '.$path.', so the sheet was not published. Check frontline-api.copies.disk (FRONTLINE_API_COPIES_DISK) and the rights on the object storage.');
    }

    /**
     * The disk of the copies did not remove the copy of an expired sheet that withdrew its scope,
     * so the record of the sheet stays and the next run removes the copy again.
     */
    public static function copyNotRemoved(string $disk, string $path): self
    {
        return new self('The disk "'.$disk.'" did not remove the copy '.$path.' of an expired sheet that withdrew its scope, so its record stays and the next run tries again. Until then, every gateway that starts counts the copy as expired. Check frontline-api.copies.disk (FRONTLINE_API_COPIES_DISK) and the right to delete on the object storage.');
    }

    /**
     * The disk of the copies puts a root or a prefix before every path, so it would write a copy
     * under another key than the one the gateways read from the top of their bucket.
     */
    public static function copyMisplaced(string $disk, string $written, string $read): self
    {
        return new self('The disk "'.$disk.'" would write the copy to '.$written.', and the gateways read it as '.$read.' from the top of their bucket. Remove "root" and "prefix" from that disk in config/filesystems.php, or point frontline-api.copies.disk (FRONTLINE_API_COPIES_DISK) at a disk without them.');
    }

    /**
     * The store already holds the sheet under this sequence or a higher one, so the counter in the
     * database is behind the store, as after a restore from a backup. The message asks for the
     * counter a day past the highest sequence the gateways report, as {@see SequenceBelowGateways}
     * does.
     */
    public static function holdsNewer(string $sheet, int $sequence): self
    {
        return new self('The store already holds the sheet "'.$sheet.'" with the sequence '.$sequence.' or a higher one. Move the counter in frontline_sequences to the highest sequence the gateways report plus a day in milliseconds, '.SheetSequence::RESTORE_MARGIN_MILLISECONDS.', then publish again.');
    }

    /**
     * The connection puts a prefix before every name, so the gateway would not find the sheets.
     */
    public static function prefixed(string $connection, string $prefix): self
    {
        return new self('The Redis connection "'.$connection.'" puts the prefix "'.$prefix.'" before every key, and the gateway reads every name exactly as the protocol writes it. Set "options.prefix" of that connection to an empty string in config/database.php.');
    }

    /**
     * The connection selects a database other than 0, so the gateway, which reads only database 0,
     * would not find the sheets.
     */
    public static function otherDatabase(string $connection, string $database): self
    {
        return new self('The Redis connection "'.$connection.'" selects the database '.$database.', and the gateway reads only database 0 of its store. Set "database" of that connection to 0 in config/database.php, and name no other database in the path or the query of its "url" or in the "options" of that connection or of all connections: products that share a store are kept apart by the start of every name, never by the number of a database.');
    }

    /**
     * The connection connects persistently and names no database. Neither client selects a database
     * then, and a persistent connection can take over a socket that another connection to the same
     * server left on another database.
     */
    public static function persistentWithoutDatabase(string $connection): self
    {
        return new self('The Redis connection "'.$connection.'" connects persistently and names no database, so it can stay on the database another connection to the same server selected, and the gateway reads only database 0 of its store. Set "database" of that connection to 0 in config/database.php, or connect it without "persistent".');
    }

    /**
     * The meter stream was read and the answer was not a list of entries by their ids. Only the type
     * of the answer is named, because a stream entry can carry anything.
     *
     * @param  mixed  $answer  what the Redis client returned, which depends on the client and its options
     */
    public static function unreadable(string $connection, mixed $answer): self
    {
        return new self('The Redis connection "'.$connection.'" answered the reading of the meter stream with '.get_debug_type($answer).', where it answers the entries by their ids.');
    }

    /**
     * The set of the gateways that report to the store was read and the answer was not the list of
     * their names. Only the type of the answer is named, as for the meter stream.
     *
     * @param  mixed  $answer  what the Redis client returned, which depends on the client and its options
     */
    public static function gatewaysUnreadable(string $connection, mixed $answer): self
    {
        return new self('The Redis connection "'.$connection.'" answered the reading of the gateways that report to it with '.get_debug_type($answer).', where it answers their names as a list.');
    }

    /**
     * The publishing script answered with something it never returns, such as an error the client
     * turned into a value.
     *
     * @param  mixed  $answer  what the Redis client returned, which depends on the client and its options
     */
    public static function answered(string $connection, mixed $answer): self
    {
        return new self('The Redis connection "'.$connection.'" answered the publication with '.self::shown($answer).', where it answers 1 for a sheet it wrote and 0 for one it refused.');
    }

    /**
     * A command that writes or removes a value was answered with something other than its answer for
     * success, such as an error the client hands back as a value: Predis does so while its option
     * `exceptions` is off, and PhpRedis answers some errors, among them `WRONGTYPE`, with false.
     *
     * @param  string  $command  the command as Redis names it: SET, DEL or HDEL
     * @param  mixed  $answer  what the Redis client returned, which depends on the client and its options
     */
    public static function commandFailed(string $connection, string $command, mixed $answer): self
    {
        $success = match ($command) {
            'SET' => 'OK',
            default => 'the number of names it removed',
        };

        return new self('The Redis connection "'.$connection.'" answered '.$command.' with '.self::shown($answer).', where it answers '.$success.'.');
    }

    /**
     * The report of a gateway the store names was read and the answer was neither the report nor the
     * client's answer for a missing one, such as an error the client hands back as a value.
     *
     * @param  mixed  $answer  what the Redis client returned, which depends on the client and its options
     */
    public static function reportUnreadable(string $connection, string $gateway, mixed $answer): self
    {
        return new self('The Redis connection "'.$connection.'" answered the reading of the report of the gateway "'.$gateway.'" with '.self::shown($answer).', where it answers the report as text, or nothing for a gateway without one.');
    }

    /**
     * The type of an answer, with the answer itself where it is true, false, a number or a text.
     *
     * @param  mixed  $answer  what the Redis client returned, which depends on the client and its options
     */
    private static function shown(mixed $answer): string
    {
        return get_debug_type($answer).match (true) {
            is_bool($answer) => $answer ? ' true' : ' false',
            is_scalar($answer) => ' "'.$answer.'"',
            default => '',
        };
    }
}
