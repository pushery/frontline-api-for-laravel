<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Exceptions;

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
     * The disk of the copies did not take a copy, so the sheet was not written to the store either.
     */
    public static function copyRefused(string $disk, string $path): self
    {
        return new self('The disk "'.$disk.'" did not take the copy '.$path.', so the sheet was not published. Check frontline-api.copies.disk (FRONTLINE_API_COPIES_DISK) and the rights on the object storage.');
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
     * database is behind the store, as after a restore from a backup.
     */
    public static function holdsNewer(string $sheet, int $sequence): self
    {
        return new self('The store already holds the sheet "'.$sheet.'" with the sequence '.$sequence.' or a higher one. Move the counter in frontline_sequences past the highest sequence the gateways report, then publish again.');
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
        return new self('The Redis connection "'.$connection.'" selects the database '.$database.', and the gateway reads only database 0 of its store. Set "database" of that connection to 0 in config/database.php, and leave the database out of the path and the query of its "url": products that share a store are kept apart by the start of every name, never by the number of a database.');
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
        $shown = match (true) {
            is_bool($answer) => $answer ? ' true' : ' false',
            is_scalar($answer) => ' "'.$answer.'"',
            default => '',
        };

        return new self('The Redis connection "'.$connection.'" answered the publication with '.get_debug_type($answer).$shown.', where it answers 1 for a sheet it wrote and 0 for one it refused.');
    }
}
