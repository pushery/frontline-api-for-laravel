<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Sheets;

use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisConnection;

/**
 * Sends a command to the store without a serializer and without compression, whatever the
 * connection carries for its other uses.
 *
 * The gateway reads every value in the store as the bytes it was written as, and writes its own the
 * same way. PhpRedis packs a value it writes and unpacks one it reads once its connection names a
 * `serializer` or a `compression`, on its entry in `database.redis` or in the shared `options`, so
 * each command runs inside Laravel's `withoutSerializationOrCompression()`, which takes both off the
 * client for that command and puts them back after it. Predis packs nothing.
 *
 * Laravel answers a lost connection with a new client built from the configuration. From Laravel
 * 13.26 on, it then sends a command it may repeat once more, on that client, which packs again;
 * before 13.26 it throws instead, and nothing goes out a second time. A command whose value or
 * answer the client packs therefore goes out again, unpacked, on the new client, as often as the
 * client is replaced while it runs. The others stay as they ran: PhpRedis packs neither the keys,
 * arguments and answer of a script nor the names a deletion removes, and a second run would change
 * what they answer.
 *
 * @internal
 */
final class StoreCommand
{
    /**
     * The commands of the store whose value or answer PhpRedis packs. Each leaves the store as it
     * was when it runs a second time: SET writes the same value, and the others only read.
     */
    private const array PACKED = ['set', 'get', 'hget', 'zrange', 'xrange'];

    /**
     * Sends the command with its parameters in the order the client takes them.
     *
     * @param  list<mixed>  $parameters
     * @return mixed the answer as the client gives it back, unpacked by nothing: a text, a number, a
     *               list or false, depending on the command and the client
     */
    public static function send(Connection $connection, string $method, array $parameters): mixed
    {
        if (! $connection instanceof PhpRedisConnection) {
            return $connection->command($method, $parameters);
        }

        do {
            $client = $connection->client();
            $answer = $connection->withoutSerializationOrCompression(static fn () => $connection->command($method, $parameters));
        } while ($connection->client() !== $client && in_array(strtolower($method), self::PACKED, true));

        return $answer;
    }
}
