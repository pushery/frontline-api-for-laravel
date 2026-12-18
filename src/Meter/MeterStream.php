<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Meter;

use Illuminate\Redis\Connections\Connection;
use Pushery\FrontlineApi\Exceptions\StoreNotUsable;
use Pushery\FrontlineApi\Sheets\StoreCommand;

/**
 * The meter stream of a product and environment, to which every gateway adds its batches. The
 * package only reads it, from a position on, so a reading that failed can be repeated as it was.
 *
 * @internal
 */
final readonly class MeterStream
{
    /**
     * The position before the first entry of every stream.
     */
    public const string START = '0-0';

    public function __construct(private Connection $connection, public string $name) {}

    /**
     * Whether a value is the id of a stream entry: milliseconds, a hyphen and a sequence number.
     */
    public static function isPosition(string $value): bool
    {
        return preg_match('/\A[0-9]{1,20}-[0-9]{1,20}\z/', $value) === 1;
    }

    /**
     * The entries after the position, oldest first and at most $count of them: the payload of each
     * entry by its id as the gateway wrote it, or null for an entry without a payload.
     *
     * @return array<string, string|null>
     */
    public function after(string $position, int $count): array
    {
        $answer = StoreCommand::send($this->connection, 'xrange', [$this->name, '('.$position, '+', $count]);

        if (! is_array($answer)) {
            throw StoreNotUsable::unreadable($this->connection->getName() ?? 'unnamed', $answer);
        }

        $entries = [];

        foreach ($answer as $id => $fields) {
            if (! is_string($id) || ! self::isPosition($id) || ! is_array($fields)) {
                throw StoreNotUsable::unreadable($this->connection->getName() ?? 'unnamed', $answer);
            }

            $payload = $fields['payload'] ?? null;
            $entries[$id] = is_string($payload) ? $payload : null;
        }

        return $entries;
    }
}
