<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Console;

use Illuminate\Console\Command;
use Pushery\FrontlineApi\Jobs\PublishRuleSheet;
use Pushery\FrontlineApi\Models\RouteBlock;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Lifts the block of a route and publishes the product sheet at once. The name need not belong to
 * a route any more: a block outlives the route it names until it is lifted. When the product sheet
 * cannot go out, the block is lifted all the same, the command names the reason and fails, and the
 * next publication carries the change.
 */
#[AsCommand(name: 'frontline:unblock')]
final class UnblockCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'frontline:unblock
        {route : The name of the blocked route}';

    /**
     * @var string
     */
    protected $description = 'Lift the block of a route, also of a name no route carries any more, and publish the product sheet';

    public function handle(): int
    {
        $route = $this->argument('route');

        // The name is compared here, byte for byte, rather than in the query: MySQL's usual collations
        // tell no capital letters apart and some ignore a space at the end, and PostgreSQL refuses a
        // name that is no UTF-8. The table holds the few routes an operator blocked.
        $keys = RouteBlock::model()::query()->get()->filter(static fn (RouteBlock $block): bool => $block->route === $route)->modelKeys();

        if ($keys === [] || RouteBlock::model()::query()->whereKey($keys)->delete() === 0) {
            $this->info(OutputFormatter::escape('"'.$route.'" is not blocked.'));

            return self::SUCCESS;
        }

        $this->info(OutputFormatter::escape('Unblocked '.$route.'. Publishing the product sheet.'));

        try {
            $this->laravel->call([new PublishRuleSheet, 'handle']);
        } catch (Throwable $exception) {
            $this->error(OutputFormatter::escape('The product sheet was not published: '.$exception->getMessage()));
            $this->line('The block is lifted, and the next product sheet that goes out carries the change, published by the scheduler each minute or by php artisan frontline:publish --product.');

            return self::FAILURE;
        }

        $this->info('The product sheet in the store carries the change.');

        return self::SUCCESS;
    }
}
