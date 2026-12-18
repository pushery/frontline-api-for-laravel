<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Sheets;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Pushery\FrontlineApi\Support\StoredTime;

/**
 * The counter every signed message the package publishes takes its sequence from: one per product
 * and environment, kept in the application's database.
 *
 * Each sequence is above the last one taken and at least the current time in milliseconds. The
 * counter never lives only in the store, so a store that was emptied cannot reset it, and the clock
 * carries it past every sequence taken before a database was restored from an older backup.
 *
 * @internal
 */
final readonly class SheetSequence
{
    /**
     * How far past the highest sequence a gateway reports the counter is moved once it fell behind
     * the gateways: a day in milliseconds. A key sheet published after the last heartbeat a gateway
     * reports carries a higher sequence that no report names, so a counter moved only just past the
     * report could stay below it, and every gateway would refuse the next version of that sheet.
     */
    public const int RESTORE_MARGIN_MILLISECONDS = 86_400_000;

    public function __construct(private DatabaseManager $database) {}

    public function next(string $product, string $environment): int
    {
        return $this->database->connection()->transaction(static function (Connection $connection) use ($product, $environment): int {
            $now = Date::now();
            $connection->table('frontline_sequences')->insertOrIgnore([
                'product' => $product,
                'environment' => $environment,
                'sequence' => 0,
                'updated_at' => StoredTime::of($connection, $now),
            ]);

            $scope = static fn (): Builder => $connection->table('frontline_sequences')
                ->where('product', $product)
                ->where('environment', $environment);
            $current = $scope()->lockForUpdate()->value('sequence');
            $next = max((is_numeric($current) ? (int) $current : 0) + 1, $now->getTimestampMs());

            $scope()->update(['sequence' => $next, 'updated_at' => StoredTime::of($connection, $now)]);

            return $next;
        });
    }
}
