<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Kernel as FoundationHttpKernel;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Routing\RouteRegistrar;
use Illuminate\Support\ServiceProvider;
use Override;
use Pushery\FrontlineApi\Console\BlockCommand;
use Pushery\FrontlineApi\Console\PublishCommand;
use Pushery\FrontlineApi\Console\RoutesCommand;
use Pushery\FrontlineApi\Console\SigningKeyCommand;
use Pushery\FrontlineApi\Console\StatusCommand;
use Pushery\FrontlineApi\Console\UnblockCommand;
use Pushery\FrontlineApi\Contracts\AbilityCatalog;
use Pushery\FrontlineApi\Contracts\KeySource;
use Pushery\FrontlineApi\Contracts\TierSource;
use Pushery\FrontlineApi\Events\KeysChanged;
use Pushery\FrontlineApi\Events\TiersChanged;
use Pushery\FrontlineApi\Exceptions\SourceNotRegistered;
use Pushery\FrontlineApi\Http\Middleware\AnswerMaintenanceInTheHouseFormat;
use Pushery\FrontlineApi\Http\Middleware\RefuseMethodOverride;
use Pushery\FrontlineApi\Http\Middleware\RefuseUnservedMethod;
use Pushery\FrontlineApi\Http\Middleware\TrustGateway;
use Pushery\FrontlineApi\Http\Middleware\VerifyFrontlineSignature;
use Pushery\FrontlineApi\Jobs\IngestMeter;
use Pushery\FrontlineApi\Jobs\PublishEverySheet;
use Pushery\FrontlineApi\Listeners\PublishChangedSheet;
use Pushery\FrontlineApi\Models\MeterCount;
use Pushery\FrontlineApi\Routing\Behavior;
use Pushery\FrontlineApi\Routing\ConfiguredAbilityCatalog;
use Pushery\FrontlineApi\Routing\Effect;
use Pushery\FrontlineApi\Routing\GuardLimit;
use Pushery\FrontlineApi\Routing\McpRoutes;
use Pushery\FrontlineApi\Routing\Reason;
use Pushery\FrontlineApi\Routing\RouteDeclaration;
use Pushery\FrontlineApi\Sheets\SheetStore;

final class FrontlineApiServiceProvider extends ServiceProvider
{
    /**
     * The sections of the config that are catalogs, as dotted paths from the config key: maps whose
     * keys the host chooses, one entry per plan, per document or per signing key. A key that a
     * published catalog leaves out was removed by the host rather than added by a later release, so
     * the merge takes a published catalog as it stands. A catalog the host never published arrives
     * whole from the default. A package lists such a section here, for example
     * 'frontline-api.plans'.
     *
     * @var list<string>
     */
    private const array CATALOG_SECTIONS = ['frontline-api.models', 'frontline-api.routes'];

    /**
     * Whether the bundled migrations are registered automatically. Disable with
     * self::ignoreMigrations() to publish and manage them in the host app instead.
     */
    public static bool $runsMigrations = true;

    /**
     * Whether the tables exist although the bundled migrations are not registered, because the
     * application migrates a copy of its own. Only ignoreMigrations(tablesExist: true) sets it, and
     * it keeps the publishing, the counting and the prune on the schedule: $runsMigrations alone
     * cannot tell tables migrated elsewhere from tables that were declined.
     */
    public static bool $tablesMigratedElsewhere = false;

    /**
     * Stops registering the bundled migrations. An application that publishes them and migrates the
     * copy passes tablesExist: true, so the sheets, the heartbeat, the meter and the prune stay on
     * the schedule.
     */
    public static function ignoreMigrations(bool $tablesExist = false): void
    {
        self::$runsMigrations = false;
        self::$tablesMigratedElsewhere = $tablesExist;
    }

    #[Override]
    public function register(): void
    {
        $this->mergeConfigRecursivelyFrom(__DIR__.'/../config/frontline-api.php', 'frontline-api');

        // The application's sources, from the classes its config names. A binding of its own in a
        // service provider replaces these, since application providers register after packages.
        $this->app->bindIf(KeySource::class, static fn (Container $app): KeySource => self::configuredSource($app, 'key source', 'keys', KeySource::class));
        $this->app->bindIf(TierSource::class, static fn (Container $app): TierSource => self::configuredSource($app, 'tier source', 'tiers', TierSource::class));
        $this->app->bindIf(AbilityCatalog::class, ConfiguredAbilityCatalog::class);

        // The declaration of a route on the API host, written as one more layer of plain data under
        // the route's action key, so that `route:cache` keeps it. On a group the layer lands in the
        // group's attributes, which Laravel merges into each route of the group, outer group first.
        Route::macro('frontline', function (
            ?Behavior $behavior = null,
            ?Reason $reason = null,
            ?Effect $effect = null,
            ?string $limitClass = null,
            ?GuardLimit $guardLimit = null,
            ?int $maxBodyBytes = null,
            ?array $mediaTypes = null,
            ?bool $cache = null,
            ?bool $stream = null,
            ?int $timeoutSeconds = null,
            ?string $operationHeader = null,
            ?bool $stealth = null,
            ?bool $anyAbility = null,
            ?array $operations = null,
        ): Route {
            $layers = $this->action[RouteDeclaration::ACTION_KEY] ?? [];
            $this->action[RouteDeclaration::ACTION_KEY] = [...(is_array($layers) ? $layers : []), RouteDeclaration::layer($behavior, $reason, $effect, $limitClass, $guardLimit, $maxBodyBytes, $mediaTypes, $cache, $stream, $timeoutSeconds, $operationHeader, $stealth, $anyAbility, $operations)];

            return $this;
        });

        RouteRegistrar::macro('frontline', function (
            ?Behavior $behavior = null,
            ?Reason $reason = null,
            ?Effect $effect = null,
            ?string $limitClass = null,
            ?GuardLimit $guardLimit = null,
            ?int $maxBodyBytes = null,
            ?array $mediaTypes = null,
            ?bool $cache = null,
            ?bool $stream = null,
            ?int $timeoutSeconds = null,
            ?string $operationHeader = null,
            ?bool $stealth = null,
            ?bool $anyAbility = null,
            ?array $operations = null,
        ): RouteRegistrar {
            $layer = RouteDeclaration::layer($behavior, $reason, $effect, $limitClass, $guardLimit, $maxBodyBytes, $mediaTypes, $cache, $stream, $timeoutSeconds, $operationHeader, $stealth, $anyAbility, $operations);

            // The group's attributes are the registrar's own, so the layer is written in its scope.
            (function () use ($layer): void {
                $layers = $this->attributes[RouteDeclaration::ACTION_KEY] ?? [];
                $this->attributes[RouteDeclaration::ACTION_KEY] = [...(is_array($layers) ? $layers : []), $layer];
            })->call($this);

            return $this;
        });

        Router::macro('frontline', function (
            ?Behavior $behavior = null,
            ?Reason $reason = null,
            ?Effect $effect = null,
            ?string $limitClass = null,
            ?GuardLimit $guardLimit = null,
            ?int $maxBodyBytes = null,
            ?array $mediaTypes = null,
            ?bool $cache = null,
            ?bool $stream = null,
            ?int $timeoutSeconds = null,
            ?string $operationHeader = null,
            ?bool $stealth = null,
            ?bool $anyAbility = null,
            ?array $operations = null,
        ): RouteRegistrar {
            $registrar = new RouteRegistrar($this);
            $layer = RouteDeclaration::layer($behavior, $reason, $effect, $limitClass, $guardLimit, $maxBodyBytes, $mediaTypes, $cache, $stream, $timeoutSeconds, $operationHeader, $stealth, $anyAbility, $operations);

            (function () use ($layer): void {
                $this->attributes[RouteDeclaration::ACTION_KEY] = [$layer];
            })->call($registrar);

            return $registrar;
        });

        // An MCP server that `Mcp::web()` registers names neither its GET nor its DELETE route, and the
        // gateway knows a route only by its name. Called on the POST route `Mcp::web()` returns, after
        // name(), middleware() and frontline(), this names the two and declares all three.
        $app = $this->app;

        Route::macro('frontlineMcp', function () use ($app): Route {
            $classes = $app->make(Repository::class)->get('frontline-api.ability_middleware');

            return McpRoutes::declare($this, $app->make(Router::class), array_values(array_filter(is_array($classes) ? $classes : [], is_string(...))));
        });
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes/frontline-api.php');

        // The check of the gateway's signature comes first in the middleware priority, so that
        // authentication or the binding of a model never answers a request the gateway did not
        // sign, and a request that bypasses the gateway learns nothing about the route. Right after
        // the proxies the application trusts are set, a request the gateway signed takes its public
        // name, scheme and client address from the gateway, so every middleware after it sees them,
        // and then a request on the API host whose method Laravel would override is refused, since
        // the gateway checked the method of the request line. Next, a request on the API host whose
        // method no route of its path serves gets the 404 of an unknown path rather than Laravel's
        // 405, which would list the methods the path serves. Last of them, a request on the API
        // host that maintenance stops gets the 503 the gateway reads as maintenance.
        $this->callAfterResolving(HttpKernel::class, static function (HttpKernel $kernel): void {
            if ($kernel instanceof FoundationHttpKernel) {
                $kernel->setGlobalMiddleware(self::afterTrustedProxies($kernel->getGlobalMiddleware()));
                $kernel->prependToMiddlewarePriority(VerifyFrontlineSignature::class);
            }
        });

        if (self::$runsMigrations) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }

        // The schedule reads and writes the package's tables, so it runs only where they exist: where
        // the package migrates them, or where the application migrates a copy of its own and said so
        // with ignoreMigrations(tablesExist: true). It reads the flags rather than the schema, since
        // asking the database at boot would put a query on every request.
        if (self::$runsMigrations || self::$tablesMigratedElsewhere) {
            // The counts of a minute older than the retention go once a day, and with them the
            // proof of a key the job recorded as authenticated last before then. model:prune
            // finds no model of a package by itself, so the package names its model, or the
            // application's model in its place. While the configuration names everything a store
            // is built from, the net that publishes the sheets runs every minute under the events,
            // and the meter stream is read every minute, each on one server at a time. Every task
            // also holds its own run against a second scheduler, for at most five of its minutes,
            // and the prune for two of its twenty-four hours, and carries a name of the package.
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule, Application $app): void {
                self::named($schedule->command('model:prune', ['--model' => [MeterCount::model()]])->daily()->withoutOverlapping(120)->onOneServer(), 'frontline-api: prune the meter counts');

                if (SheetStore::isConfigured($app->make(Repository::class))) {
                    self::named($schedule->job(new PublishEverySheet)->everyMinute()->withoutOverlapping(5)->onOneServer(), 'frontline-api: publish every sheet');
                    self::named($schedule->job(new IngestMeter)->everyMinute()->withoutOverlapping(5)->onOneServer(), 'frontline-api: count the meter');
                }
            });
        }

        // An event of the application queues the publication of the sheet it changed.
        $this->callAfterResolving(Dispatcher::class, static function (Dispatcher $events): void {
            $events->listen([KeysChanged::class, TiersChanged::class], PublishChangedSheet::class);
        });

        if ($this->app->runningInConsole()) {
            $this->registerPublishing();
            $this->commands([BlockCommand::class, PublishCommand::class, RoutesCommand::class, SigningKeyCommand::class, StatusCommand::class, UnblockCommand::class]);
        }
    }

    /**
     * The source the config names under `frontline-api.sources`, resolved from the container.
     *
     * @template TSource of object
     *
     * @param  string  $source  what the source is called in the message when it is missing
     * @param  class-string<TSource>  $contract
     * @return TSource
     */
    private static function configuredSource(Container $app, string $source, string $name, string $contract): object
    {
        $configKey = 'frontline-api.sources.'.$name;
        $class = $app->make(Repository::class)->get($configKey);

        if (! is_string($class) || ! is_a($class, $contract, true)) {
            throw SourceNotRegistered::for($source, $contract, $configKey, $class);
        }

        // A binding of the class can hand back another object than the class itself.
        $resolved = $app->make($class);

        if (! $resolved instanceof $contract) {
            throw SourceNotRegistered::resolvedOther($configKey, $class, $contract, $resolved);
        }

        return $resolved;
    }

    /**
     * Lay the shipped defaults under a published config file, all the way down.
     *
     * Laravel's own `mergeConfigFrom()` is a single `array_merge` at the top level, so it asks
     * one question per top-level key: is it there? A host that published the config file has
     * every top-level key, so a key that a later release adds inside one of those blocks would
     * never arrive, and the block the host published would win whole.
     *
     * Nothing would error or log: the new setting would read as `null` (or as `[]`). A feature
     * added in a minor release would be off for exactly the hosts that customized that area, and
     * a corrected security default would not take effect, for as long as the host keeps the file
     * it published.
     *
     * Recursion stops at a list on either side, because a list is a value, not a structure.
     * `array_merge_recursive()` concatenates lists and `array_replace_recursive()` merges them by
     * index: a host narrowing a shipped `['web', 'api']` to `['admin']` gets back
     * `['web', 'api', 'admin']` from the first and `['admin', 'api']` from the second. Both hand
     * back an entry the host removed, which on an allowlist is a security regression. Here the
     * published list replaces the shipped one whole.
     *
     * `array_is_list([])` is true, which is the behavior wanted here: an empty array is a host
     * saying "none", and descending into it could only re-introduce what it emptied.
     *
     * Recursion stops at a catalog as well, a section named in CATALOG_SECTIONS. Its keys are the
     * host's, so a key missing from the published catalog is one the host removed, and laying the
     * default under it would hand that entry back.
     *
     * A host with a cached config is not merged at runtime: the cache already holds the merge
     * `config:cache` did when it ran. A key a later release adds is missing from it until the host
     * caches again, so a package that reads a nested key needs its read-site fallback to agree with
     * the shipped default.
     */
    private function mergeConfigRecursivelyFrom(string $path, string $key): void
    {
        if ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached()) {
            return;
        }

        $shipped = require $path;

        $repository = $this->app->make(Repository::class);
        $existing = $repository->get($key);

        // Both sides come off disk or out of the container, so neither is provably
        // string-keyed here — a config array is just an array. The recursion below is
        // written for exactly that: it asks whether a value is a list, never whether a key
        // is a string.
        $repository->set($key, $this->mergeConfigSections(
            is_array($shipped) ? $shipped : [],
            is_array($existing) ? $existing : [],
            $key.'.',
            self::CATALOG_SECTIONS,
        ));
    }

    /**
     * @param  array<array-key, mixed>  $shipped
     * @param  array<array-key, mixed>  $published
     * @param  string  $path  the dotted path of the two maps, so a catalog is recognized at any depth
     * @param  list<string>  $catalogs  the dotted paths of the catalogs, which the merge takes as published
     * @return array<array-key, mixed>
     */
    private function mergeConfigSections(array $shipped, array $published, string $path = '', array $catalogs = []): array
    {
        foreach ($shipped as $key => $value) {
            if (! array_key_exists($key, $published)) {
                $published[$key] = $value;

                continue;
            }

            // Recurse only where both sides are maps and the section is no catalog. If either is a
            // list, or the published value is a scalar or an explicit null, what the host wrote
            // stands. An explicit null is a value like any other here, which keeps "write => null
            // to switch this off" working exactly as a shipped config file describes it.
            if (is_array($value) && is_array($published[$key]) && ! array_is_list($value) && ! array_is_list($published[$key]) && ! in_array($path.$key, $catalogs, true)) {
                $published[$key] = $this->mergeConfigSections($value, $published[$key], $path.$key.'.', $catalogs);
            }
        }

        return $published;
    }

    private function registerPublishing(): void
    {
        // Resolve publish targets through the Application contract's path methods, which answer
        // for the application this provider was registered with, rather than through the
        // config_path()/database_path() helpers, which ask the global container.
        //
        // Each group carries the bare 'frontline-api' umbrella tag on top of its
        // specific one, so `vendor:publish --tag="frontline-api"` publishes every
        // resource at once — the tag convention Laravel's official package skeleton
        // establishes.
        //
        // The umbrella covers what a host adapts by editing a file: the config. It has
        // two exceptions, and a package can grow into either without a warning, because
        // publishing more is not an error anywhere:
        //
        //   * Migration tags split per opt-in layer. A published migration runs. A package
        //     that separates its migration tags does so that a host which enabled one layer
        //     never creates the other layers' tables. One umbrella command would undo that,
        //     and the damage would show at the host's next `php artisan migrate`, not at
        //     publish time. With a single migration group, as here, the umbrella may carry it.
        //   * Tags that write to the same destination and exclude each other, such as two
        //     variants of one view set of which the host picks one. Under a common tag the
        //     registration order decides which survives, and the result is undefined.
        $this->publishes([
            __DIR__.'/../config/frontline-api.php' => $this->app->configPath('frontline-api.php'),
        ], ['frontline-api', 'frontline-api-config']);

        $this->publishesMigrations([
            __DIR__.'/../database/migrations' => $this->app->databasePath('migrations'),
        ], ['frontline-api', 'frontline-api-migrations']);
    }

    /**
     * The global middleware with the gateway's trust, the refusal of a method override, the refusal of
     * a method no route of a path serves and the answer of maintenance in the house format right after
     * the middleware that sets the proxies the application trusts, Laravel's `TrustProxies` or a class
     * that extends it, or first where there is none. Laravel's maintenance mode comes after them.
     *
     * @param  array<array-key, mixed>  $middleware
     * @return list<mixed>
     */
    private static function afterTrustedProxies(array $middleware): array
    {
        $ours = [TrustGateway::class, RefuseMethodOverride::class, RefuseUnservedMethod::class, AnswerMaintenanceInTheHouseFormat::class];
        $ordered = [];
        $placed = false;

        foreach ($middleware as $entry) {
            $ordered[] = $entry;

            if (! $placed && is_string($entry) && is_a($entry, TrustProxies::class, true)) {
                array_push($ordered, ...$ours);
                $placed = true;
            }
        }

        return $placed ? $ordered : [...$ours, ...$ordered];
    }

    /**
     * Gives a task the package schedules its name, for the schedule list and for
     * `spatie/laravel-schedule-monitor`. The monitor knows a job by its class, which the name
     * replaces, so the task takes the same name through the monitor's `monitorName` macro wherever
     * the application registers it. The macro is called through `__call`, as `Event` declares no
     * such method, and an application without the monitor has no macro to call.
     */
    private static function named(Event $event, string $name): void
    {
        $event->name($name);

        if (Event::hasMacro('monitorName')) {
            $event->__call('monitorName', [$name]);
        }
    }
}
