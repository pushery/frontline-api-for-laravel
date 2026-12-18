<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Testing;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Override;
use Pushery\FrontlineApi\Jobs\PublishesSheet;
use UnitEnum;

/**
 * The store the gateways read, held in memory for an application's tests: it takes the sheets the
 * package publishes the way the store takes them, and gives each one back decoded.
 *
 * `bind()` puts it in place of the Redis connection `frontline-api.store.connection` names, and every
 * other Redis connection of the application stays as it was. It answers the commands the package
 * sends to the store: the publishing script, which writes a sheet only above the sequence its index
 * records and answers its own repetition as written, the index itself, the heartbeat, the removal of
 * a withdrawn scope, the gateways' reports, of which it holds none, and the meter stream, which it
 * holds empty.
 */
final class FakeSheetStore extends Connection implements Factory
{
    /**
     * The name of the connection the store answers under while the configuration names none.
     */
    public const string CONNECTION = 'frontline';

    /**
     * The label of the key `useTestSigningKey()` signs with.
     */
    public const string TEST_KEY_ID = 'test';

    /**
     * What the store holds under each name.
     *
     * @var array<string, string>
     */
    private array $values = [];

    /**
     * The sequence each index records, by the index's name and the sheet's name.
     *
     * @var array<string, array<string, int>>
     */
    private array $index = [];

    /**
     * Every sheet the publishing script wrote, in order.
     *
     * @var list<array{sheet: string, sequence: int}>
     */
    private array $publications = [];

    private function __construct(string $name, private readonly ?Factory $others)
    {
        $this->setName($name);
    }

    /**
     * Puts a store in memory in place of the connection the configuration names, `frontline` while
     * it names none, without a key prefix and in database 0, fakes the disk of the copies, and
     * returns the store. Every other Redis connection goes to the Redis manager the application had.
     */
    public static function bind(): self
    {
        $container = Container::getInstance();
        $config = $container->make(Repository::class);
        $name = $config->get('frontline-api.store.connection');
        $name = is_string($name) && $name !== '' ? $name : self::CONNECTION;
        $disk = $config->get('frontline-api.copies.disk');
        $others = $container->bound('redis') ? $container->make('redis') : null;
        $store = new self($name, $others instanceof Factory ? $others : null);

        $config->set([
            'frontline-api.store.connection' => $name,
            'database.redis.'.$name.'.prefix' => null,
            'database.redis.'.$name.'.options.prefix' => '',
            'database.redis.'.$name.'.database' => '0',
            'database.redis.'.$name.'.url' => null,
        ]);
        $container->instance('redis', $store);
        Storage::fake(is_string($disk) && $disk !== '' ? $disk : PublishesSheet::DEFAULT_COPIES_DISK);

        return $store;
    }

    /**
     * Signs every sheet with a key that grows from a fixed seed, so that a test publishes without a
     * key of its own, and returns the key's public half as a gateway holds it, in base64. It refuses
     * to run outside the environment `testing`, because anybody can derive the secret half.
     */
    public static function useTestSigningKey(): string
    {
        $container = Container::getInstance();

        if ($container->make(Application::class)->environment('testing') !== true) {
            throw new LogicException('The test signing key signs only in the environment "testing": anybody can derive its secret half.');
        }

        $pair = sodium_crypto_sign_seed_keypair(str_repeat("\x07", SODIUM_CRYPTO_SIGN_SEEDBYTES));

        $container->make(Repository::class)->set([
            'frontline-api.signing.key' => base64_encode(sodium_crypto_sign_secretkey($pair)),
            'frontline-api.signing.key_id' => self::TEST_KEY_ID,
        ]);

        return base64_encode(sodium_crypto_sign_publickey($pair));
    }

    /**
     * The sheet last published under a name, decoded: `product`, `keys`, `keys:<tenant>` or
     * `heartbeat`, or null while the store holds none.
     *
     * @return array<array-key, mixed>|null
     */
    public function sheet(string $name): ?array
    {
        $envelope = json_decode($this->envelope($name) ?? 'null', true);
        $payload = is_array($envelope) && is_string($envelope['payload'] ?? null) ? base64_decode($envelope['payload'], true) : false;
        $sheet = is_string($payload) ? json_decode($payload, true) : null;

        return is_array($sheet) ? $sheet : null;
    }

    /**
     * The envelope last published under a name, as the store holds it, with its signatures, or null
     * while the store holds none.
     */
    public function envelope(string $name): ?string
    {
        return $this->values[$this->namespace().($name === 'heartbeat' ? 'pub:heartbeat' : 'pub:sheet:'.$name)] ?? null;
    }

    /**
     * The sequence the index records for a sheet, or null while it records none.
     */
    public function sequence(string $name): ?int
    {
        return $this->index[$this->namespace().'pub:index'][$name] ?? null;
    }

    /**
     * Every sheet the publishing script wrote, in order, by its name and sequence.
     *
     * @return list<array{sheet: string, sequence: int}>
     */
    public function publications(): array
    {
        return $this->publications;
    }

    /**
     * @param  mixed  $method  the command, as Laravel's connections take it, a string by convention
     * @param  array<array-key, mixed>  $parameters
     * @return mixed what the store answers: a count, a flag, a value, a list or the entries of a stream, by command
     */
    #[Override]
    public function command(mixed $method, array $parameters = []): mixed
    {
        $arguments = array_map($this->text(...), array_values($parameters));

        return match (strtolower(is_string($method) ? $method : '')) {
            'eval' => $this->publish($arguments),
            'hget' => isset($this->index[$arguments[0] ?? ''][$arguments[1] ?? '']) ? (string) $this->index[$arguments[0] ?? ''][$arguments[1] ?? ''] : null,
            'get' => $this->values[$arguments[0] ?? ''] ?? null,
            'set' => $this->set($arguments[0] ?? '', $arguments[1] ?? ''),
            'del' => $this->delete($arguments[0] ?? ''),
            'hdel' => $this->forget($arguments[0] ?? '', $arguments[1] ?? ''),
            'zrange', 'xrange' => [],
            default => throw new LogicException('The package sends its store no '.(is_string($method) ? $method : 'such command').'.'),
        };
    }

    /**
     * The store itself under its own name, and the application's connection under every other one.
     * A name that is neither a string nor an enum asks for the default connection, as an empty one
     * does in Laravel's Redis manager.
     *
     * @param  mixed  $name  the name of a connection of `database.redis`, or null for the default one
     */
    #[Override]
    public function connection(mixed $name = null): Connection
    {
        if ($name === $this->getName()) {
            return $this;
        }

        if (! $this->others instanceof Factory) {
            throw new LogicException('The application has no Redis connection "'.(is_string($name) ? $name : 'default').'" beside the fake sheet store.');
        }

        return $this->others->connection(is_string($name) || $name instanceof UnitEnum ? $name : null);
    }

    /**
     * The package subscribes to nothing in its store.
     *
     * @param  mixed  $channels  the channels, a name or a list of names
     * @param  mixed  $method  `subscribe` or `psubscribe`
     */
    #[Override]
    public function createSubscription(mixed $channels, Closure $callback, mixed $method = 'subscribe'): void
    {
        throw new LogicException('The package subscribes to nothing in its store.');
    }

    /**
     * The publishing script: the script, the number of keys, the sheet's name in the store, the index,
     * the sheet's name, its sequence, the envelope and the channel it is announced on. The same
     * publication sent again answers 1 and writes nothing, as the script does.
     *
     * @param  list<string>  $arguments
     */
    private function publish(array $arguments): int
    {
        $index = $arguments[3] ?? '';
        $sheet = $arguments[4] ?? '';
        $sequence = is_numeric($arguments[5] ?? null) ? (int) $arguments[5] : 0;
        $recorded = $this->index[$index][$sheet] ?? null;

        if ($recorded !== null && $recorded >= $sequence) {
            return $recorded === $sequence && ($this->values[$arguments[2] ?? ''] ?? null) === ($arguments[6] ?? '') ? 1 : 0;
        }

        $this->index[$index][$sheet] = $sequence;
        $this->values[$arguments[2] ?? ''] = $arguments[6] ?? '';
        $this->publications[] = ['sheet' => $sheet, 'sequence' => $sequence];

        return 1;
    }

    private function set(string $key, string $value): bool
    {
        $this->values[$key] = $value;

        return true;
    }

    private function delete(string $key): int
    {
        $existed = isset($this->values[$key]);
        unset($this->values[$key]);

        return $existed ? 1 : 0;
    }

    private function forget(string $index, string $field): int
    {
        $existed = isset($this->index[$index][$field]);
        unset($this->index[$index][$field]);

        return $existed ? 1 : 0;
    }

    /**
     * @param  mixed  $value  an argument of a command, which the package sends as a string or a number
     */
    private function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * The part every name of the configured product and environment starts with.
     */
    private function namespace(): string
    {
        $config = Container::getInstance()->make(Repository::class);
        $product = $config->get('frontline-api.product');
        $environment = $config->get('frontline-api.environment');

        return 'frontline:v1:'.(is_string($product) ? $product : '').':'.(is_string($environment) ? $environment : '').':';
    }
}
