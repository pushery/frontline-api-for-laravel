<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Sheets;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\ConfigurationUrlParser;
use Pushery\FrontlineApi\Exceptions\StoreNotUsable;
use Pushery\FrontlineApi\Keys\KeyScope;
use Pushery\FrontlineApi\Meter\MeterStream;
use Pushery\FrontlineApi\Support\SheetValue;

/**
 * The store the gateways read their sheets from: a Redis or Valkey that holds each sheet's envelope,
 * an index of the sequence last published per sheet, and a channel that announces each publication.
 *
 * Every name starts with `frontline:v1:<product>:<environment>:` and stands in the store exactly as
 * written, so the connection carries no key prefix of its own.
 *
 * @internal
 */
final readonly class SheetStore
{
    /**
     * Writes the envelope, records its sequence in the index and announces the sheet's name, as one
     * step and only while the index holds a lower sequence for the sheet, or none. A writer that
     * comes late can therefore never replace a newer sheet.
     *
     * KEYS: the sheet's envelope, the index. ARGV: the sheet's name, its sequence, the envelope, the
     * channel.
     */
    private const string PUBLISH = <<<'LUA'
        local recorded = redis.call('HGET', KEYS[2], ARGV[1])
        if recorded and tonumber(recorded) >= tonumber(ARGV[2]) then
            return 0
        end
        redis.call('SET', KEYS[1], ARGV[3])
        redis.call('HSET', KEYS[2], ARGV[1], ARGV[2])
        redis.call('PUBLISH', ARGV[4], ARGV[1])
        return 1
        LUA;

    /**
     * The form of a product the protocol writes: 2 to 10 letters a-z.
     */
    private const string PRODUCT = '/\A[a-z]{2,10}\z/';

    /**
     * The environments a product has in the protocol.
     */
    private const string ENVIRONMENT = '/\A(?:live|test)\z/';

    public string $product;

    public string $environment;

    /**
     * The part every name of the product and environment starts with.
     */
    public string $namespace;

    public function __construct(private Connection $connection, string $product, string $environment)
    {
        $this->product = SheetValue::matching('store product', $product, self::PRODUCT, '2 to 10 letters a-z');
        $this->environment = SheetValue::matching('store environment', $environment, self::ENVIRONMENT, '"live" or "test"');
        $this->namespace = 'frontline:v1:'.$this->product.':'.$this->environment.':';
    }

    /**
     * The store the configuration names: `frontline-api.store.connection` for the product and the
     * environment of `frontline-api`, refused while one of them is missing or of another form than the
     * protocol writes, and when that connection puts a prefix before its keys or selects a database
     * other than 0, the only one the gateway reads.
     *
     * @throws StoreNotUsable
     */
    public static function fromConfig(Repository $config, RedisFactory $redis): self
    {
        $settings = self::settings($config);

        if ($settings === null) {
            throw StoreNotUsable::notConfigured();
        }

        $databaseRedis = $config->get('database.redis');
        $redisConfiguration = is_array($databaseRedis) ? $databaseRedis : [];
        self::assertWithoutPrefix($redisConfiguration, $settings['connection']);
        self::assertGatewayDatabase($redisConfiguration, $settings['connection']);

        return new self($redis->connection($settings['connection']), $settings['product'], $settings['environment']);
    }

    /**
     * Whether the configuration names all fromConfig() builds a store from: the Redis connection,
     * and a product and an environment of the form the protocol writes. The schedule asks it before
     * it plans a job that needs the store.
     *
     * @internal
     */
    public static function isConfigured(Repository $config): bool
    {
        return self::settings($config) !== null;
    }

    /**
     * The settings a store is built from, or null while one of them is missing or of a form the
     * constructor refuses. A value can reach the configuration past the check its file makes, as a
     * literal in a published file or one set while the application runs.
     *
     * @return array{connection: string, product: string, environment: string}|null
     */
    private static function settings(Repository $config): ?array
    {
        $connection = $config->get('frontline-api.store.connection');
        $product = $config->get('frontline-api.product');
        $environment = $config->get('frontline-api.environment');

        if (! is_string($connection) || $connection === ''
            || ! is_string($product) || preg_match(self::PRODUCT, $product) !== 1
            || ! is_string($environment) || preg_match(self::ENVIRONMENT, $environment) !== 1) {
            return null;
        }

        return ['connection' => $connection, 'product' => $product, 'environment' => $environment];
    }

    /**
     * The key prefix a connection of the `database.redis` configuration puts before every name.
     *
     * Laravel's connectors take it from the connection's own `prefix`, else from its own
     * `options.prefix`, else from the shared `options.prefix`; an option set to null still replaces
     * the shared one. A prefix would move every name away from where the gateway reads it.
     *
     * @param  array<array-key, mixed>  $redis  the `database.redis` configuration
     */
    public static function prefixOf(array $redis, string $connection): string
    {
        $own = is_array($redis[$connection] ?? null) ? $redis[$connection] : [];
        $ownOptions = is_array($own['options'] ?? null) ? $own['options'] : [];
        $shared = is_array($redis['options'] ?? null) ? $redis['options'] : [];

        $prefix = match (true) {
            isset($own['prefix']) => $own['prefix'],
            array_key_exists('prefix', $ownOptions) => $ownOptions['prefix'],
            array_key_exists('prefix', $shared) => $shared['prefix'],
            default => null,
        };

        return is_scalar($prefix) ? (string) $prefix : '';
    }

    /**
     * Fails unless the named connection of the `database.redis` configuration writes names as given.
     *
     * @param  array<array-key, mixed>  $redis  the `database.redis` configuration
     */
    public static function assertWithoutPrefix(array $redis, string $connection): void
    {
        $prefix = self::prefixOf($redis, $connection);

        if ($prefix !== '') {
            throw StoreNotUsable::prefixed($connection, $prefix);
        }
    }

    /**
     * The database a connection of the `database.redis` configuration selects, as Laravel's
     * connectors read it: the connection's own `database`, which a `url` overrides with its path or
     * its query, and 0 where neither names one.
     *
     * @param  array<array-key, mixed>  $redis  the `database.redis` configuration
     */
    public static function databaseOf(array $redis, string $connection): string
    {
        $own = is_array($redis[$connection] ?? null) ? $redis[$connection] : [];
        $parsed = new ConfigurationUrlParser()->parseConfiguration(['database' => $own['database'] ?? null, 'url' => $own['url'] ?? null]);
        $database = $parsed['database'] ?? null;

        return match (true) {
            $database === null, $database === '' => '0',
            is_int($database) => (string) $database,
            is_string($database) && preg_match('/\A[0-9]+\z/', $database) === 1 => (string) (int) $database,
            is_scalar($database) => (string) $database,
            default => get_debug_type($database),
        };
    }

    /**
     * Fails unless the named connection of the `database.redis` configuration selects database 0,
     * the only one the gateway reads.
     *
     * @param  array<array-key, mixed>  $redis  the `database.redis` configuration
     */
    public static function assertGatewayDatabase(array $redis, string $connection): void
    {
        $database = self::databaseOf($redis, $connection);

        if ($database !== '0') {
            throw StoreNotUsable::otherDatabase($connection, $database);
        }
    }

    /**
     * The name of the key sheet of a scope: `keys` for the product, `keys:<tenant>` for a tenant.
     */
    public static function keySheetName(KeyScope $scope): string
    {
        return $scope->tenant === null ? 'keys' : 'keys:'.$scope->tenant;
    }

    /**
     * The scope whose key sheet goes by the name, or null for a name of no key sheet.
     */
    public static function keyScopeOf(string $name): ?KeyScope
    {
        return match (true) {
            $name === 'keys' => KeyScope::product(),
            preg_match('/\Akeys:[a-z0-9]{1,32}\z/', $name) === 1 => KeyScope::tenant(substr($name, 5)),
            default => null,
        };
    }

    /**
     * Publishes a sheet's envelope under its name: `product`, `keys` or `keys:<tenant>`.
     *
     * @return bool true when the envelope was written and announced, false when the index already
     *              holds this sequence or a higher one for the sheet, and nothing was written
     */
    public function publish(string $sheet, int $sequence, string $envelope): bool
    {
        $this->sheetName($sheet);
        SheetValue::between('sheet sequence', $sequence, 1, SheetValue::LARGEST_INTEGER);

        $keys = [$this->namespace.'pub:sheet:'.$sheet, $this->namespace.'pub:index'];
        $arguments = [$sheet, (string) $sequence, $envelope, $this->namespace.'pub:changed'];

        // PhpRedis takes the script's keys and arguments as one array with their count after it;
        // Laravel's eval() on that connection reorders them, while Predis takes them as written.
        $answer = $this->connection instanceof PhpRedisConnection
            ? $this->connection->eval(self::PUBLISH, 2, ...$keys, ...$arguments)
            : $this->connection->command('eval', [self::PUBLISH, 2, ...$keys, ...$arguments]);

        return match ($answer) {
            1 => true,
            0 => false,
            default => throw StoreNotUsable::answered($this->connection->getName() ?? 'unnamed', $answer),
        };
    }

    /**
     * Removes a sheet from the store and its name from the index, once the key sheet that withdrew
     * its scope has expired. The gateways no longer count it, so nothing is announced.
     */
    public function withdraw(string $sheet): void
    {
        $this->connection->command('del', [$this->namespace.'pub:sheet:'.$this->sheetName($sheet)]);
        $this->connection->command('hdel', [$this->namespace.'pub:index', $sheet]);
    }

    /**
     * Writes the envelope of the heartbeat. The gateway reads it each round of its reconciliation,
     * so it is neither indexed nor announced.
     */
    public function heartbeat(string $envelope): void
    {
        $this->connection->command('set', [$this->namespace.'pub:heartbeat', $envelope]);
    }

    /**
     * The report each gateway of the product and environment wrote last, by the gateway's name, for
     * every gateway the store names that has a report. A report lives three minutes, so a gateway
     * that stopped drops out of the list. A name that PHP reads as a whole number, such as `42` but
     * not `042`, is a key of type int, as PHP stores every such key of an array.
     *
     * @return array<array-key, string>
     */
    public function reports(): array
    {
        $names = $this->connection->command('zrange', [$this->namespace.'gw:gateways', 0, -1]);
        $reports = [];

        foreach (is_array($names) ? $names : throw StoreNotUsable::gatewaysUnreadable($this->connection->getName() ?? 'unnamed', $names) as $name) {
            if (! is_string($name) || preg_match('/\A[a-z0-9][a-z0-9.-]{0,62}\z/', $name) !== 1) {
                continue;
            }

            $report = $this->connection->command('get', [$this->namespace.'gw:report:'.$name]);

            if (is_string($report)) {
                $reports[$name] = $report;
            }
        }

        ksort($reports, SORT_STRING);

        return $reports;
    }

    /**
     * The meter stream the gateways of the product and environment add their batches to.
     */
    public function meter(): MeterStream
    {
        return new MeterStream($this->connection, $this->namespace.'gw:meter');
    }

    /**
     * The sequence the index records for a sheet, or null while it records none, as after the store
     * was emptied.
     */
    public function recorded(string $sheet): ?int
    {
        $answer = $this->connection->command('hget', [$this->namespace.'pub:index', $this->sheetName($sheet)]);

        return is_numeric($answer) ? (int) $answer : null;
    }

    private function sheetName(string $sheet): string
    {
        return SheetValue::matching('sheet name', $sheet, '/\A(?:product|keys(?::[a-z0-9]{1,32})?)\z/', '"product", "keys" or "keys:" followed by a tenant part');
    }
}
