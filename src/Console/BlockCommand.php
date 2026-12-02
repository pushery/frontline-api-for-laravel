<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Pushery\FrontlineApi\Exceptions\InvalidRouteDeclaration;
use Pushery\FrontlineApi\Jobs\PublishRuleSheet;
use Pushery\FrontlineApi\Models\RouteBlock;
use Pushery\FrontlineApi\Routing\RouteDeclaration;
use Pushery\FrontlineApi\Routing\RouteDeclarations;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Blocks a route on the API host without a deployment, and publishes the product sheet at once.
 *
 * The gateway answers a blocked route with `503` and the code `route_blocked`, a stealth route with
 * the `404` of an unknown path. The block is a row in the database, so clearing a cache does not
 * lift it; `frontline:unblock` does. When the product sheet cannot go out, the block stands all the
 * same, the command names the reason and fails, and the next publication carries the block.
 */
#[AsCommand(name: 'frontline:block')]
final class BlockCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'frontline:block
        {route : The name of the route on the API host}
        {--reason= : Why the route is blocked, kept with the block}';

    /**
     * @var string
     */
    protected $description = 'Block a route on the API host without a deployment, and publish the product sheet';

    public function handle(RouteDeclarations $declarations): int
    {
        $route = $this->argument('route');
        $reason = $this->option('reason');
        $reason = is_string($reason) ? trim($reason) : '';

        if ($reason === '' || Str::length($reason) > RouteBlock::REASON_LENGTH) {
            $this->error('A block needs a reason of 1 to '.RouteBlock::REASON_LENGTH.' characters: --reason="..."');

            return self::FAILURE;
        }

        try {
            $names = array_map(static fn (RouteDeclaration $declaration): string => $declaration->entry['name'], $declarations->declarations());
        } catch (InvalidRouteDeclaration $exception) {
            $this->error(OutputFormatter::escape($exception->getMessage()));

            return self::FAILURE;
        }

        if (! in_array($route, $names, true)) {
            $this->error(OutputFormatter::escape('No route on the API host is named "'.$route.'".'));

            return self::FAILURE;
        }

        RouteBlock::model()::query()->updateOrCreate(['route' => $route], ['reason' => $reason, 'blocked_at' => Date::now()]);
        $this->info(OutputFormatter::escape('Blocked '.$route.'. Publishing the product sheet.'));

        try {
            $this->laravel->call([new PublishRuleSheet, 'handle']);
        } catch (Throwable $exception) {
            $this->error(OutputFormatter::escape('The product sheet was not published: '.$exception->getMessage()));
            $this->line('The block stands, and the next product sheet that goes out carries it, published by the scheduler each minute or by php artisan frontline:publish --product.');

            return self::FAILURE;
        }

        $this->info('The product sheet in the store carries the block.');

        return self::SUCCESS;
    }
}
