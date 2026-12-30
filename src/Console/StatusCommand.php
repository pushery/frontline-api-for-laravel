<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Console;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\QueryException;
use Pushery\FrontlineApi\Exceptions\StoreNotUsable;
use Pushery\FrontlineApi\Health\FrontlineHealth;
use Pushery\FrontlineApi\Health\HealthResult;
use Pushery\FrontlineApi\Health\HealthStatus;
use Pushery\FrontlineApi\Models\RouteBlock;
use Pushery\FrontlineApi\Routing\RouteDeclarations;
use Pushery\FrontlineApi\Sheets\PublishedSheets;
use Pushery\FrontlineApi\Status\FrontlineState;
use Pushery\FrontlineApi\Support\ReadsSwitches;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Shows at a glance whether the gateways of the application work from current sheets and whether
 * their counts arrive: every sheet last published with the keys a key sheet lists and the last
 * time it could not go out anew, every gateway that reports, the reading of the meter stream, a
 * block whose route is gone, and the verdicts of the health checks. It fails when a check fails,
 * so a deployment script can stop on it.
 *
 * @phpstan-type Sheet array{name: string, sequence: int, published_at: string, age_minutes: int, expires_at: string, withdrawn: bool, key_count: int|null, refused_at: string|null, refused_reason: string|null}
 * @phpstan-type Gateway array{gateway: string, version: string, protocols: list<int>, mode: string, product_sheet: int|null, key_sheets: int, holds_published_sheets: bool, reported_at: string}
 * @phpstan-type Start array{gateway: string, boot: string, batch: int, lost: int, lost_at: string|null, read_at: string}
 * @phpstan-type Meter array{read_at: string|null, last_batch_at: string|null, position: string|null, oldest_waiting_minutes: int, discarded: int, discarded_at: string|null, discarded_reason: string|null, starts: list<Start>}
 * @phpstan-type Block array{route: string, reason: string, blocked_at: string}
 * @phpstan-type Check array{check: string, status: string, message: string}
 * @phpstan-type Status array{product: string, environment: string, checked_at: string, sheets: list<Sheet>, gateways: list<Gateway>, unreadable_reports: list<string>, store_readable: bool, meter: Meter, blocks_without_route: list<Block>, checks: list<Check>}
 */
#[AsCommand(name: 'frontline:status')]
final class StatusCommand extends Command
{
    use ReadsSwitches;

    /**
     * @var string
     */
    protected $signature = 'frontline:status {--json : Print the same as one JSON object, adding the reason of every refusal and of the last discarded entry}';

    /**
     * @var string
     */
    protected $description = 'Show the sheets, the gateways and the meter, judged by the health checks';

    public function handle(Repository $config, RedisFactory $redis, PublishedSheets $published, FrontlineHealth $health, RouteDeclarations $declarations): int
    {
        $json = $this->option('json') === true;

        try {
            $state = FrontlineState::read($config, $redis, $published);
            $blocks = $this->blocksWithoutRoute($declarations);
        } catch (StoreNotUsable|QueryException $exception) {
            // A database that does not answer, or lacks a table of the package, is named like a store
            // the package cannot use, so that --json prints an object in this case too.
            $message = $exception instanceof QueryException ? 'The database could not be read: '.$exception->getMessage() : $exception->getMessage();

            if ($json) {
                // The message quotes a setting as the host wrote it, in whatever encoding that was.
                $this->output->writeln(json_encode(['error' => $message], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), OutputStyle::OUTPUT_RAW);
            } else {
                $this->error(OutputFormatter::escape($message));
            }

            return self::FAILURE;
        }

        $checks = $health->judge($state);
        $status = $this->status($state, $checks, $blocks);

        if ($json) {
            // A text from the database, such as the reason of a block a host wrote through the model,
            // can hold bytes of another encoding: each prints as U+FFFD instead of stopping the JSON.
            $this->output->writeln(json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), OutputStyle::OUTPUT_RAW);
        } else {
            $this->print($status);
        }

        foreach ($checks as $check) {
            if ($check->status === HealthStatus::Failed) {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    /**
     * Everything the command shows, as the JSON option prints it.
     *
     * @param  list<HealthResult>  $checks
     * @param  list<Block>  $blocks
     * @return Status
     */
    private function status(FrontlineState $state, array $checks, array $blocks): array
    {
        $digest = PublishedSheets::digest($state->current());
        $meter = $state->meter;
        $sheets = [];
        $gateways = [];
        $starts = [];
        $verdicts = [];

        foreach ($state->sheets as $sheet) {
            $sheets[] = [
                'name' => $sheet['name'],
                'sequence' => $sheet['sequence'],
                'published_at' => $this->time($sheet['published_at']),
                'age_minutes' => intdiv($state->now->getTimestamp() - $sheet['published_at']->getTimestamp(), 60),
                'expires_at' => $this->time($sheet['expires_at']),
                'withdrawn' => $sheet['withdrawn'],
                'key_count' => $sheet['key_count'],
                'refused_at' => $sheet['refused_at'] instanceof DateTimeImmutable ? $this->time($sheet['refused_at']) : null,
                'refused_reason' => $sheet['refused_reason'],
            ];
        }

        foreach ($state->gateways as $report) {
            $gateways[] = [
                'gateway' => $report->gateway,
                'version' => $report->version,
                'protocols' => $report->protocols,
                'mode' => $report->mode,
                'product_sheet' => $report->productSheet,
                'key_sheets' => $report->keySheets,
                'holds_published_sheets' => $report->sheetsDigest === $digest,
                'reported_at' => $this->time($report->reportedAt),
            ];
        }

        foreach ($meter->boots as $boot) {
            $starts[] = [
                'gateway' => $boot['gateway'],
                'boot' => $boot['boot'],
                'batch' => $boot['batch'],
                'lost' => $boot['lost'],
                'lost_at' => $boot['lost_at'] === null ? null : $this->time($boot['lost_at']),
                'read_at' => $this->time($boot['read_at']),
            ];
        }

        foreach ($checks as $check) {
            $verdicts[] = ['check' => $check->check, 'status' => $check->status->value, 'message' => $check->message];
        }

        return [
            'product' => $state->product,
            'environment' => $state->environment,
            'checked_at' => $this->time($state->now),
            'sheets' => $sheets,
            'gateways' => $gateways,
            'unreadable_reports' => $state->unreadableReports,
            'store_readable' => $state->storeReadable,
            'meter' => [
                'read_at' => $meter->readAt instanceof DateTimeImmutable ? $this->time($meter->readAt) : null,
                'last_batch_at' => $meter->lastBatchAt() instanceof DateTimeImmutable ? $this->time($meter->lastBatchAt()) : null,
                'position' => $meter->position,
                'oldest_waiting_minutes' => intdiv($meter->behindSeconds($state->now), 60),
                'discarded' => $meter->discarded,
                'discarded_at' => $meter->discardedAt instanceof DateTimeImmutable ? $this->time($meter->discardedAt) : null,
                'discarded_reason' => $meter->discardedReason,
                'starts' => $starts,
            ],
            'blocks_without_route' => $blocks,
            'checks' => $verdicts,
        ];
    }

    /**
     * @param  Status  $status
     */
    private function print(array $status): void
    {
        $sheets = [];
        $gateways = [];
        $starts = [];

        foreach ($status['sheets'] as $sheet) {
            $sheets[] = $this->cells([$sheet['name'], $sheet['sequence'], $sheet['published_at'], $sheet['age_minutes'], $sheet['expires_at'], $sheet['withdrawn'] ? 'yes' : 'no', $sheet['key_count'] ?? 'none', $sheet['refused_at'] ?? 'no']);
        }

        foreach ($status['gateways'] as $gateway) {
            $gateways[] = $this->cells([
                $gateway['gateway'],
                $gateway['version'],
                implode(', ', $gateway['protocols']),
                $gateway['mode'],
                $gateway['product_sheet'] ?? 'none',
                $gateway['key_sheets'],
                $gateway['holds_published_sheets'] ? 'yes' : 'no',
                $gateway['reported_at'],
            ]);
        }

        foreach ($status['meter']['starts'] as $start) {
            $starts[] = $this->cells([$start['gateway'], $start['boot'], $start['batch'], $start['lost'], $start['lost_at'] ?? 'none', $start['read_at']]);
        }

        $meter = $status['meter'];
        $readings = [$this->cells([
            $meter['read_at'] ?? 'never',
            $meter['last_batch_at'] ?? 'never',
            $meter['position'] ?? 'none',
            $meter['oldest_waiting_minutes'],
            $meter['discarded'],
            $meter['discarded_at'] ?? 'never',
        ])];
        $this->line(OutputFormatter::escape('Product '.$status['product'].' in '.$status['environment'].', checked at '.$status['checked_at'].'.'));
        $this->table(['Sheet', 'Sequence', 'Published at', 'Age (minutes)', 'Expires at', 'Withdrawn', 'Keys', 'Refused at'], $sheets);
        $this->table(['Gateway', 'Version', 'Protocols', 'Mode', 'Product sheet', 'Key sheets', 'Holds the published sheets', 'Reported at'], $gateways);
        $this->table(['Meter last read', 'Last batch read', 'Position', 'Oldest batch waiting (minutes)', 'Discarded', 'Last discarded'], $readings);
        $this->table(['Gateway', 'Start', 'Last batch', 'Lost', 'Last gap', 'Last read'], $starts);

        foreach ($status['unreadable_reports'] as $gateway) {
            $this->warn(OutputFormatter::escape('The report of the gateway "'.$gateway.'" is no report this package reads.'));
        }

        foreach ($status['blocks_without_route'] as $block) {
            $this->warn(OutputFormatter::escape('The block on "'.$block['route'].'", set at '.$block['blocked_at'].' with the reason "'.$block['reason'].'", names no route on the API host. Lift it with php artisan frontline:unblock '.$block['route'].'.'));
        }

        foreach ($status['checks'] as $check) {
            $line = str_pad($check['status'], 8).str_pad($check['check'], 11).$check['message'];

            if ($check['status'] === HealthStatus::Ok->value) {
                $this->info(OutputFormatter::escape($line));
            } elseif ($check['status'] === HealthStatus::Warning->value) {
                $this->warn(OutputFormatter::escape($line));
            } else {
                $this->error(OutputFormatter::escape($line));
            }
        }
    }

    /**
     * A row of a table with every text escaped, so the formatter prints a stored value as it stands
     * rather than reading a tag in it as a style.
     *
     * @param  list<int|string>  $cells
     * @return list<int|string>
     */
    private function cells(array $cells): array
    {
        return array_map(static fn (int|string $cell): int|string => is_string($cell) ? OutputFormatter::escape($cell) : $cell, $cells);
    }

    /**
     * The blocks whose route the API host no longer has. A block lives on until it is lifted, and the
     * gateway finds no route of its name to block. Without an API host in `frontline-api.host` no
     * route can be named, so no block is judged, and the product sheet names the setting when it
     * cannot go out.
     *
     * @return list<Block>
     */
    private function blocksWithoutRoute(RouteDeclarations $declarations): array
    {
        if ($declarations->host() === null) {
            return [];
        }

        $names = [];
        $blocks = [];

        foreach ($declarations->routes() as $route) {
            $names[] = $route->getName();
        }

        foreach (RouteBlock::model()::query()->orderBy('route')->get() as $block) {
            if (! in_array($block->route, $names, true)) {
                $blocks[] = ['route' => $block->route, 'reason' => $block->reason, 'blocked_at' => $this->time($block->blocked_at)];
            }
        }

        return $blocks;
    }

    private function time(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
