<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Sheets;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Arr;
use Illuminate\Support\ConfigurationUrlParser;
use Pushery\FrontlineApi\Exceptions\StoreNotUsable;
use Pushery\FrontlineApi\Keys\KeyScope;
use Pushery\FrontlineApi\Meter\MeterBatch;
use Pushery\FrontlineApi\Meter\MeterStream;
use Pushery\FrontlineApi\Support\SheetValue;
use Stringable;

/**
 * The store the gateways read their sheets from: a Redis or Valkey that holds each sheet's envelope,
 * an index of the sequence last published per sheet, and a channel that announces each publication.
 *
 * Every name starts with `frontline:v1:<product>:<environment>:` and goes into the store exactly as
 * written, so the connection carries no key prefix of its own. Every value goes in and comes out as
 * the bytes the gateway reads and writes: each command is sent without a serializer and without
 * compression, whichever the connection names.
 *
 * The connection is resolved at the first command, never while the store is built: PhpRedis
 * connects as soon as Laravel hands its connection out, Predis at its first command, so a store
 * that does not answer fails at the first reading or writing with either client.
 *
 * @internal
 */
final class SheetStore
{
    /**
     * Writes the envelope, records its sequence in the index and announces the sheet's name, as one
     * step and only while the index holds a lower sequence for the sheet, or none. A writer that
     * comes late can therefore never replace a newer sheet.
     *
     * The same publication sent again finds its own sequence in the index and its own envelope
     * under the sheet's name, and answers 1 without writing or announcing anything a second time.
     * That happens when the connection breaks after the script ran and before its answer arrived,
     * and Laravel sends the command again under the connection's `command_retries`, which it reads
     * from 13.26 on. The same sequence with another envelope answers 0, like a higher one.
     *
     * KEYS: the sheet's envelope, the index. ARGV: the sheet's name, its sequence, the envelope, the
     * channel.
     */
    private const string PUBLISH = <<<'LUA'
        local recorded = redis.call('HGET', KEYS[2], ARGV[1])
        if recorded and tonumber(recorded) >= tonumber(ARGV[2]) then
            if tonumber(recorded) == tonumber(ARGV[2]) and redis.call('GET', KEYS[1]) == ARGV[3] then
                return 1
            end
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
    public const string PRODUCT = '/\A[a-z]{2,10}\z/';

    /**
     * The environments a product has in the protocol.
     */
    public const string ENVIRONMENT = '/\A(?:live|test)\z/';

    public readonly string $product;

    public readonly string $environment;

    /**
     * The part every name of the product and environment starts with.
     */
    public readonly string $namespace;

    /**
     * The connection, once the first command resolved it.
     */
    private ?Connection $resolved = null;

    /**
     * Takes the connection, or a closure that resolves it at the first command.
     *
     * @param  (Closure(): Connection)|Connection  $connection
     */
    public function __construct(private readonly Connection|Closure $connection, string $product, string $environment)
    {
        $this->product = SheetValue::matching('store product', $product, self::PRODUCT, '2 to 10 letters a-z');
        $this->environment = SheetValue::matching('store environment', $environment, self::ENVIRONMENT, '"live" or "test"');
        $this->namespace = 'frontline:v1:'.$this->product.':'.$this->environment.':';
    }

    /**
     * The store the configuration names: `frontline-api.store.connection` for the product and the
     * environment of `frontline-api`, refused while one of them is missing or of another form than the
     * protocol writes, while `database.redis` does not define that connection, when it reaches more
     * than one server, and when it puts a prefix before its keys, selects a database other than 0,
     * the only one the gateway reads, or connects persistently without naming that database.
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
        self::assertDefined($redisConfiguration, $settings['connection']);
        self::assertSingleServer($redisConfiguration, $settings['connection']);
        self::assertWithoutPrefix($redisConfiguration, $settings['connection']);
        self::assertGatewayDatabase($redisConfiguration, $settings['connection']);

        return new self(static fn (): Connection => $redis->connection($settings['connection']), $settings['product'], $settings['environment']);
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
     * Fails unless the `database.redis` configuration defines the named connection, as a connection
     * of its own or as a cluster, the two entries Laravel resolves a connection from. A connection
     * the configuration lacks would otherwise be judged by the prefix every connection shares.
     *
     * @param  array<array-key, mixed>  $redis  the `database.redis` configuration
     */
    public static function assertDefined(array $redis, string $connection): void
    {
        $clusters = is_array($redis['clusters'] ?? null) ? $redis['clusters'] : [];

        if (! isset($redis[$connection]) && ! isset($clusters[$connection])) {
            throw StoreNotUsable::undefinedConnection($connection);
        }
    }

    /**
     * Fails when the named connection reaches more than one server: as a cluster, which Laravel
     * resolves where `database.redis` has no connection of that name, or under Predis as a list of
     * servers, which Predis connects to as a cluster or a replication. The gateways read the store
     * from a single server, and a cluster refuses the one command that writes a sheet together with
     * the index of the sheets unless both names fall into the same slot. PhpRedis reads no list and
     * connects to the host of the connection.
     *
     * @param  array<array-key, mixed>  $redis  the `database.redis` configuration
     */
    public static function assertSingleServer(array $redis, string $connection): void
    {
        $clusters = is_array($redis['clusters'] ?? null) ? $redis['clusters'] : [];
        $entry = $redis[$connection] ?? null;

        $cluster = ! isset($redis[$connection]) && isset($clusters[$connection]);
        $servers = self::clientOf($redis) === 'predis' && is_array($entry) && self::listsServers($entry);

        if ($cluster || $servers) {
            throw StoreNotUsable::severalServers($connection);
        }
    }

    /**
     * Whether Predis reads the entry of a connection as a list of servers, which it does once the
     * settings Laravel hands it hold a server, a setting without a name, at index 0. Where the entry
     * has a `url`, Laravel merges the parts of that URL into the entry, and the merge numbers the
     * servers anew from 0.
     *
     * @param  array<array-key, mixed>  $entry  the entry of the connection in the `database.redis` configuration
     */
    private static function listsServers(array $entry): bool
    {
        $servers = array_values(array_filter($entry, is_int(...), ARRAY_FILTER_USE_KEY));

        return ($entry['url'] ?? null) ? isset($servers[0]) : isset($entry[0]);
    }

    /**
     * The client Laravel connects the `database.redis` configuration with: the one its `client`
     * names, and PhpRedis where it names none.
     *
     * @param  array<array-key, mixed>  $redis  the `database.redis` configuration
     */
    private static function clientOf(array $redis): string
    {
        $client = $redis['client'] ?? null;

        return is_string($client) ? $client : 'phpredis';
    }

    /**
     * The key prefix a connection of the `database.redis` configuration puts before every name.
     *
     * Laravel's connectors take it from the connection's own `prefix`, else from its own
     * `options.prefix`, else from the shared `options.prefix`; an option set to null still replaces
     * the shared one. The connection's own settings are read as entryOf() gives them, so a `prefix`
     * in the query of its URL counts as its own. A prefix would move every name away from where the
     * gateway reads it.
     *
     * @param  array<array-key, mixed>  $redis  the `database.redis` configuration
     */
    public static function prefixOf(array $redis, string $connection): string
    {
        $own = self::entryOf($redis, $connection);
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
     * The database a connection of the `database.redis` configuration selects, as the client of the
     * configuration reads it, and 0 where nothing names one.
     *
     * PhpRedis takes the last of the connection's own `database`, a `database` among the shared
     * `options` and one among the connection's own `options`, the order its connector merges them
     * in. Predis takes the connection's own `database`, and where the connection names none, the
     * one among its default parameters: the connection's own `options.parameters`, else the shared
     * `options.parameters.<connection>`, else the shared `options.parameters`. The connection's own
     * settings are read as entryOf() gives them, so the path and the query of its URL count as its
     * own.
     *
     * @param  array<array-key, mixed>  $redis  the `database.redis` configuration
     */
    public static function databaseOf(array $redis, string $connection): string
    {
        $database = self::selectedDatabase($redis, $connection);

        return match (true) {
            $database === null, $database === '' => '0',
            is_int($database) => (string) $database,
            is_string($database) && preg_match('/\A[0-9]+\z/', $database) === 1 => (string) (int) $database,
            is_scalar($database) => (string) $database,
            default => get_debug_type($database),
        };
    }

    /**
     * The setting databaseOf() reads the database from, as it stands, or null where nothing names
     * one.
     *
     * @param  array<array-key, mixed>  $redis  the `database.redis` configuration
     * @return mixed the value as the configuration holds it, of any type, which databaseOf() reads
     */
    private static function selectedDatabase(array $redis, string $connection): mixed
    {
        $own = self::entryOf($redis, $connection);
        $ownOptions = is_array($own['options'] ?? null) ? $own['options'] : [];
        $shared = is_array($redis['options'] ?? null) ? $redis['options'] : [];

        if (self::clientOf($redis) === 'predis') {
            return array_key_exists('database', $own)
                ? $own['database']
                : (self::defaultParameters($ownOptions, $shared, $connection)['database'] ?? null);
        }

        foreach ([$ownOptions, $shared, $own] as $settings) {
            if (array_key_exists('database', $settings)) {
                return $settings['database'];
            }
        }

        return null;
    }

    /**
     * The default parameters Predis fills the parameters of a connection up with, where the
     * connection names none of its own: the connection's own `options.parameters`, else the shared
     * `options.parameters.<connection>`, else the shared `options.parameters`, as Laravel hands them
     * to Predis. None where that setting is no map.
     *
     * @param  array<array-key, mixed>  $ownOptions  the `options` of the connection
     * @param  array<array-key, mixed>  $shared  the `options` of all connections
     * @return array<array-key, mixed>
     */
    private static function defaultParameters(array $ownOptions, array $shared, string $connection): array
    {
        $parameters = array_key_exists('parameters', $ownOptions)
            ? $ownOptions['parameters']
            : Arr::get($shared, 'parameters.'.$connection, Arr::get($shared, 'parameters', []));

        return is_array($parameters) ? $parameters : [];
    }

    /**
     * The settings of a connection of the `database.redis` configuration as Laravel's connectors
     * receive them: a URL, given as the entry itself or under its `url`, parsed into its parts, with
     * the database its path names and every setting its query names over the entry's own. An entry
     * that is neither a map nor a URL gives none. A map's settings without a name are left out:
     * they are the servers of a connection given as a list, which only Predis reads and
     * assertSingleServer() refuses.
     *
     * @param  array<array-key, mixed>  $redis  the `database.redis` configuration
     * @return array<string, mixed>
     */
    private static function entryOf(array $redis, string $connection): array
    {
        $entry = $redis[$connection] ?? null;
        $parser = new ConfigurationUrlParser;

        if (is_string($entry)) {
            return $parser->parseConfiguration($entry);
        }

        return is_array($entry) ? $parser->parseConfiguration(array_filter($entry, is_string(...), ARRAY_FILTER_USE_KEY)) : [];
    }

    /**
     * Fails unless the named connection of the `database.redis` configuration selects database 0,
     * the only one the gateway reads, and unless it names that database where it connects
     * persistently: a persistent connection can take over a socket that another connection to the
     * same server left on another database, and a client selects a database only where the
     * connection names one.
     *
     * @param  array<array-key, mixed>  $redis  the `database.redis` configuration
     */
    public static function assertGatewayDatabase(array $redis, string $connection): void
    {
        $database = self::databaseOf($redis, $connection);

        if ($database !== '0') {
            throw StoreNotUsable::otherDatabase($connection, $database);
        }

        if (self::connectsPersistently($redis, $connection) && ! self::selectsDatabase($redis, $connection)) {
            throw StoreNotUsable::persistentWithoutDatabase($connection);
        }
    }

    /**
     * Whether the client of the `database.redis` configuration connects the named connection
     * persistently.
     *
     * PhpRedis does so for a `persistent` that PHP reads as true, the last of the connection's own
     * setting, one among the shared `options` and one among the connection's own `options`, the
     * order its connector merges them in. Predis does so for a `persistent` among the parameters of
     * the connection, its own and else its default one, which it reads as false only where it is
     * empty, 0, false, "false", "off" or "no".
     *
     * @param  array<array-key, mixed>  $redis  the `database.redis` configuration
     */
    private static function connectsPersistently(array $redis, string $connection): bool
    {
        $own = self::entryOf($redis, $connection);
        $ownOptions = is_array($own['options'] ?? null) ? $own['options'] : [];
        $shared = is_array($redis['options'] ?? null) ? $redis['options'] : [];

        if (self::clientOf($redis) === 'predis') {
            $persistent = array_key_exists('persistent', $own)
                ? $own['persistent']
                : (self::defaultParameters($ownOptions, $shared, $connection)['persistent'] ?? null);

            return match (true) {
                $persistent === null => false,
                is_scalar($persistent) => ! in_array(strtolower(trim((string) $persistent)), ['', '0', 'false', 'off', 'no'], true),
                default => true,
            };
        }

        foreach ([$ownOptions, $shared, $own] as $settings) {
            if (array_key_exists('persistent', $settings)) {
                return (bool) $settings['persistent'];
            }
        }

        return false;
    }

    /**
     * Whether the client of the `database.redis` configuration selects the database of the named
     * connection when it connects, which both do only where the connection names one: PhpRedis for
     * every setting but null, Predis for one that is neither null nor empty. It is asked once
     * databaseOf() names 0, so the setting is then null, empty or a 0.
     *
     * @param  array<array-key, mixed>  $redis  the `database.redis` configuration
     */
    private static function selectsDatabase(array $redis, string $connection): bool
    {
        $database = self::selectedDatabase($redis, $connection);

        return $database !== null && ($database !== '' || self::clientOf($redis) !== 'predis');
    }

    /**
     * The scope whose key sheet goes by the name, or null for a name of no key sheet.
     */
    public static function keyScopeOf(string $name): ?KeyScope
    {
        return match (true) {
            $name === 'keys' => KeyScope::product(),
            preg_match('/\A'.MeterBatch::SHEET.'\z/', $name) === 1 => KeyScope::tenant(substr($name, 5)),
            default => null,
        };
    }

    /**
     * Publishes a sheet's envelope under its name: `product`, `keys` or `keys:<tenant>`.
     *
     * @return bool true when the envelope was written and announced, or the store already holds
     *              this envelope under this sequence, as after the command was sent again; false
     *              when the index already holds a higher sequence for the sheet, or this one with
     *              another envelope, and nothing was written
     */
    public function publish(string $sheet, int $sequence, string $envelope): bool
    {
        $this->sheetName($sheet);
        SheetValue::between('sheet sequence', $sequence, 1, SheetValue::LARGEST_INTEGER);

        $keys = [$this->namespace.'pub:sheet:'.$sheet, $this->namespace.'pub:index'];
        $arguments = [$sheet, (string) $sequence, $envelope, $this->namespace.'pub:changed'];

        // PhpRedis takes the script's keys and arguments as one array with their count after it,
        // while Predis takes the count first and then the keys and arguments, as written.
        $connection = $this->connection();
        $parameters = $connection instanceof PhpRedisConnection
            ? [self::PUBLISH, [...$keys, ...$arguments], 2]
            : [self::PUBLISH, 2, ...$keys, ...$arguments];
        $answer = StoreCommand::send($connection, 'eval', $parameters);

        return match ($answer) {
            1 => true,
            0 => false,
            default => throw StoreNotUsable::answered($connection->getName() ?? 'unnamed', $answer),
        };
    }

    /**
     * Removes a sheet from the store and its name from the index, once the key sheet that withdrew
     * its scope has expired. The gateways no longer count it, so nothing is announced.
     *
     * @throws StoreNotUsable when the store answers either removal with anything but a number
     */
    public function withdraw(string $sheet): void
    {
        $this->change('del', [$this->namespace.'pub:sheet:'.$this->sheetName($sheet)]);
        $this->change('hdel', [$this->namespace.'pub:index', $sheet]);
    }

    /**
     * Writes the envelope of the heartbeat. The gateway reads it each round of its reconciliation,
     * so it is neither indexed nor announced.
     *
     * @throws StoreNotUsable when the store answers the writing with anything but its answer for success
     */
    public function heartbeat(string $envelope): void
    {
        $this->change('set', [$this->namespace.'pub:heartbeat', $envelope]);
    }

    /**
     * The report each gateway of the product and environment wrote last, by the gateway's name, for
     * every gateway the store names that has a report. A name of another form than a gateway's, as
     * {@see MeterBatch::GATEWAY} writes it, is passed over. The gateways drop a gateway from that
     * list a minute after it last shared its usage with them, and its report lives three minutes, so
     * a gateway that stopped drops out after a minute while another runs, and once its report
     * expires otherwise. A name that PHP reads as a whole number, such as `42` but not `042`, is a
     * key of type int, as PHP stores every such key of an array.
     *
     * A report the client answers with an error it hands back as a value is refused. PhpRedis
     * answers some errors, such as `WRONGTYPE`, with false, as it answers a missing report, so under
     * PhpRedis such a report reads as missing.
     *
     * @return array<array-key, string>
     *
     * @throws StoreNotUsable when the list of names or a report is answered with something else
     */
    public function reports(): array
    {
        $connection = $this->connection();
        $names = StoreCommand::send($connection, 'zrange', [$this->namespace.'gw:gateways', 0, -1]);
        $reports = [];

        foreach (is_array($names) ? $names : throw StoreNotUsable::gatewaysUnreadable($connection->getName() ?? 'unnamed', $names) as $name) {
            if (! is_string($name) || preg_match('/\A'.MeterBatch::GATEWAY.'\z/', $name) !== 1) {
                continue;
            }

            $report = StoreCommand::send($connection, 'get', [$this->namespace.'gw:report:'.$name]);

            if (is_string($report)) {
                $reports[$name] = $report;
            } elseif ($report !== null && $report !== false) {
                throw StoreNotUsable::reportUnreadable($connection->getName() ?? 'unnamed', $name, $report);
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
        return new MeterStream($this->connection(), $this->namespace.'gw:meter');
    }

    /**
     * The sequence the index records for a sheet, or null while it records none, as after the store
     * was emptied.
     */
    public function recorded(string $sheet): ?int
    {
        $answer = StoreCommand::send($this->connection(), 'hget', [$this->namespace.'pub:index', $this->sheetName($sheet)]);

        return is_numeric($answer) ? (int) $answer : null;
    }

    /**
     * Sends a command that writes or removes a value, and refuses every answer but the one for
     * success: a number for DEL and HDEL, and for SET true from PhpRedis, or OK, as the status
     * Predis answers or as the text PhpRedis answers while it returns replies literally. Either
     * client can hand an error back as a value instead of throwing it: Predis while its option
     * `exceptions` is off, PhpRedis for errors such as `WRONGTYPE`, which it answers with false.
     *
     * @param  'set'|'del'|'hdel'  $method
     * @param  list<string>  $parameters
     *
     * @throws StoreNotUsable
     */
    private function change(string $method, array $parameters): void
    {
        $connection = $this->connection();
        $answer = StoreCommand::send($connection, $method, $parameters);
        $done = match ($method) {
            'set' => $answer === true || ((is_string($answer) || $answer instanceof Stringable) && (string) $answer === 'OK'),
            default => is_int($answer),
        };

        if (! $done) {
            throw StoreNotUsable::commandFailed($connection->getName() ?? 'unnamed', strtoupper($method), $answer);
        }
    }

    /**
     * The connection, resolved at the first command and kept from then on.
     */
    private function connection(): Connection
    {
        return $this->resolved ??= $this->connection instanceof Closure ? ($this->connection)() : $this->connection;
    }

    private function sheetName(string $sheet): string
    {
        return SheetValue::matching('sheet name', $sheet, '/\A(?:product|'.MeterBatch::SHEET.')\z/', '"product", "keys" or "keys:" followed by a tenant part');
    }
}
