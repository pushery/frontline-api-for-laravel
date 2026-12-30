<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Pushery\FrontlineApi\Routing\RouteDeclaration;
use Pushery\FrontlineApi\Routing\RouteDeclarations;
use Pushery\FrontlineApi\Support\Quantity;
use Pushery\FrontlineApi\Support\ReadsSwitches;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Writes the route list of the API host into the repository, or compares the list with the routes.
 *
 * The list holds each route's entry of the product sheet, in the order Laravel matches the routes,
 * so a change to a route or its declaration shows as a change of the file in a pull request. It
 * leaves out the rest of the product sheet, such as the product, the environment and the tiers, and
 * whether an operator blocked a route. A field a route does not declare stands at its default, and
 * the limit class, the body limit and the timeout take theirs from `frontline-api.declaration` as
 * the configuration of the run sets it, so the list is written and checked under the same
 * configuration. While RouteDeclarations::problems() names a problem, the command prints it, writes
 * nothing and fails.
 */
#[AsCommand(name: 'frontline:routes')]
final class RoutesCommand extends Command
{
    use ReadsSwitches;

    /**
     * The route list where `frontline-api.routes_file` names none, relative to the application's
     * base path, the default of the shipped config file.
     */
    private const string DEFAULT_ROUTES_FILE = 'resources/api/frontline-routes.json';

    /**
     * @var string
     */
    protected $signature = 'frontline:routes {--check : Compare the list with the routes, and write nothing}';

    /**
     * @var string
     */
    protected $description = 'Write the declared routes of the API host to the route list, or check the list against them';

    public function handle(RouteDeclarations $declarations, Repository $config): int
    {
        $problems = $declarations->problems();

        if ($problems !== []) {
            foreach ($problems as $problem) {
                $this->error(OutputFormatter::escape($problem));
            }

            return self::FAILURE;
        }

        $entries = array_map(static fn (RouteDeclaration $declaration): array => $declaration->entry, $declarations->declarations());

        $list = json_encode(['routes' => $entries], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
        $file = $this->path($config);

        if ($this->option('check') !== true) {
            if (! is_dir(dirname($file))) {
                mkdir(dirname($file), 0o755, true);
            }

            file_put_contents($file, $list);
            $this->info(OutputFormatter::escape('Wrote '.Quantity::of(count($entries), 'route', 'routes').' to '.$file.'.'));

            return self::SUCCESS;
        }

        $written = is_file($file) ? (string) file_get_contents($file) : null;

        if ($written === $list) {
            $this->info(OutputFormatter::escape('The route list matches the '.Quantity::of(count($entries), 'route', 'routes').' of the API host.'));

            return self::SUCCESS;
        }

        foreach ($this->differences($written, $list) as $difference) {
            $this->error(OutputFormatter::escape($difference));
        }

        $this->line('Run php artisan frontline:routes to write the list again, under the frontline-api.declaration settings this check runs with: the list holds their defaults.');

        return self::FAILURE;
    }

    /**
     * The file the list is written to: `frontline-api.routes_file`, relative to the application's base
     * path unless it is absolute.
     */
    private function path(Repository $config): string
    {
        $file = $config->get('frontline-api.routes_file');
        $file = is_string($file) && $file !== '' ? $file : self::DEFAULT_ROUTES_FILE;

        return str_starts_with($file, '/') ? $file : $this->laravel->basePath($file);
    }

    /**
     * One line per route the list lacks, holds in excess or holds otherwise, and one when only the
     * order or the form of the file differs.
     *
     * @return list<string>
     */
    private function differences(?string $written, string $list): array
    {
        if ($written === null) {
            return ['The route list does not exist yet.'];
        }

        $before = $this->byName($written);
        $after = $this->byName($list);
        $differences = [];

        foreach (array_keys(array_diff_key($after, $before)) as $name) {
            $differences[] = 'Added: '.$name;
        }

        foreach (array_keys(array_diff_key($before, $after)) as $name) {
            $differences[] = 'Removed: '.$name;
        }

        foreach (array_intersect_key($after, $before) as $name => $entry) {
            $fields = [];

            foreach ($entry as $field => $value) {
                if (($before[$name][$field] ?? null) !== $value) {
                    $fields[] = $field;
                }
            }

            foreach (array_keys(array_diff_key($before[$name], $entry)) as $field) {
                $fields[] = $field;
            }

            if ($fields !== []) {
                $differences[] = 'Changed: '.$name.' ('.implode(', ', array_unique($fields)).')';
            }
        }

        return $differences !== [] ? $differences : ['The routes are the same, in another order or another form of the file.'];
    }

    /**
     * The entries of a route list by their names; a file that is no route list reads as empty. A
     * name that PHP reads as a whole number, such as `42`, is a key of type int.
     *
     * @return array<array-key, array<array-key, mixed>>
     */
    private function byName(string $list): array
    {
        $decoded = json_decode($list, true);
        $routes = is_array($decoded) && is_array($decoded['routes'] ?? null) ? $decoded['routes'] : [];
        $byName = [];

        foreach ($routes as $entry) {
            if (is_array($entry) && is_string($entry['name'] ?? null)) {
                $byName[$entry['name']] = $entry;
            }
        }

        return $byName;
    }
}
