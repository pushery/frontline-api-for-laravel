<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use InvalidArgumentException;
use Pushery\FrontlineApi\Contracts\KeySource;
use Pushery\FrontlineApi\Jobs\PublishesSheet;
use Pushery\FrontlineApi\Jobs\PublishKeySheet;
use Pushery\FrontlineApi\Jobs\PublishRuleSheet;
use Pushery\FrontlineApi\Jobs\WithdrawKeySheet;
use Pushery\FrontlineApi\Keys\KeyScope;
use Pushery\FrontlineApi\Sheets\PublishedSheet;
use Pushery\FrontlineApi\Sheets\PublishedSheets;
use Pushery\FrontlineApi\Sheets\SheetStore;
use Pushery\FrontlineApi\Support\ReadsSwitches;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Publishes the sheets at once, without the queue: the product sheet and the key sheet of every
 * scope, as a step of a deployment, or some of them. A sheet the store holds unchanged is left alone
 * unless `--force` asks for a new one, the way back from a damaged sheet. With every key sheet,
 * `--force` also signs anew the key sheet that withdraws a scope the key source no longer names,
 * which is never renewed, so that a change of the signing key reaches it too; one whose lifetime
 * has ended is removed instead.
 *
 * A failure is reported by its message, never with a trace, and fails the command once every other
 * sheet was tried.
 */
#[AsCommand(name: 'frontline:publish')]
final class PublishCommand extends Command
{
    use ReadsSwitches;

    /**
     * @var string
     */
    protected $signature = 'frontline:publish
        {--product : Publish the product sheet only; with --scope, the product sheet and then that key sheet}
        {--keys : Publish the key sheets only}
        {--scope= : Publish the key sheet of one scope only: "product", or the tenant part of a tenant scope}
        {--force : Publish a sheet the store holds unchanged as well, under a new sequence, and with every key sheet the ones that withdraw a scope}';

    /**
     * @var string
     */
    protected $description = 'Publish the product sheet and the key sheets at once, and say what went out';

    /**
     * The product sheet first, with `--product`, or when neither `--keys` nor `--scope` is given.
     * Then the key sheet of one scope with `--scope`, or else the key sheet of every scope of the key
     * source, unless only `--product` is given, and with `--force` after them the key sheet of every
     * scope on record the key source no longer names. The product sheet needs no key source, so a
     * key source that cannot name its scopes, or a `--scope` that names none of them, is reported
     * after the product sheet was tried.
     */
    public function handle(Container $container): int
    {
        $scope = $this->option('scope');
        $scope = is_string($scope) && $scope !== '' ? $scope : null;
        $product = $this->option('product') === true;
        $keys = $this->option('keys') === true;
        $succeeded = true;

        if ($product || (! $keys && $scope === null)) {
            $succeeded = $this->publish($container, new PublishRuleSheet);
        }

        if ($scope !== null) {
            try {
                $named = $this->namedScope($container->make(KeySource::class)->scopes(), $scope);
            } catch (Throwable $exception) {
                $this->error(OutputFormatter::escape($exception->getMessage()));

                return self::FAILURE;
            }

            return $this->publish($container, new PublishKeySheet($named)) && $succeeded ? self::SUCCESS : self::FAILURE;
        }

        if ($product && ! $keys) {
            return $succeeded ? self::SUCCESS : self::FAILURE;
        }

        try {
            $scopes = [...$container->make(KeySource::class)->scopes()];
        } catch (Throwable $exception) {
            $this->error(OutputFormatter::escape('The key sheets were not published: '.$exception->getMessage()));

            return self::FAILURE;
        }

        foreach ($scopes as $keyScope) {
            $succeeded = $this->publish($container, new PublishKeySheet($keyScope)) && $succeeded;
        }

        if ($this->option('force') !== true) {
            return $succeeded ? self::SUCCESS : self::FAILURE;
        }

        try {
            $withdrawn = $this->withdrawnScopes($container, $scopes);
        } catch (Throwable $exception) {
            $this->error(OutputFormatter::escape('The key sheets that withdraw a scope were not signed anew: '.$exception->getMessage()));

            return self::FAILURE;
        }

        foreach ($withdrawn as $keyScope) {
            $succeeded = $this->publish($container, new WithdrawKeySheet($keyScope)) && $succeeded;
        }

        return $succeeded ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Publishes one sheet and says what went out, or why it did not. A withdrawal runs forced only,
     * so it goes out anew, or is removed once its lifetime has ended, as the job decides under the
     * lock of the sheet: one that publishes nothing had ended its lifetime and was removed, and one
     * that fails was neither published nor removed.
     */
    private function publish(Container $container, PublishesSheet $job): bool
    {
        $job->force = $this->option('force') === true;
        $sheet = match (true) {
            $job instanceof WithdrawKeySheet => $this->keySheet($job->scope, 'The withdrawn key sheet'),
            $job instanceof PublishKeySheet => $this->keySheet($job->scope, 'The key sheet'),
            default => 'The product sheet',
        };
        $failed = $job instanceof WithdrawKeySheet ? ' was neither published nor removed: ' : ' was not published: ';

        try {
            $published = $container->call($job->handle(...));
        } catch (Throwable $exception) {
            $this->error(OutputFormatter::escape($sheet.$failed.$exception->getMessage()));

            return false;
        }

        $this->line(OutputFormatter::escape(match (true) {
            $published instanceof PublishedSheet => $sheet.' went out under the sequence '.$published->sequence.', '.$published->bytes.' bytes.',
            $job instanceof WithdrawKeySheet => $sheet.' had ended its lifetime and was removed.',
            default => $sheet.' stands unchanged in the store; --force publishes it again.',
        }));

        return true;
    }

    /**
     * The scopes with a key sheet on record that the key source no longer names. The net withdraws
     * each with a key sheet without keys and never renews that sheet, so only `--force` signs it
     * anew under the keys of the moment, as a change of the signing key needs.
     *
     * @param  array<KeyScope>  $named
     * @return list<KeyScope>
     */
    private function withdrawnScopes(Container $container, array $named): array
    {
        $store = SheetStore::fromConfig($container->make(Repository::class), $container->make(RedisFactory::class));
        $names = array_map(static fn (KeyScope $scope): string => $scope->sheetName(), $named);
        $withdrawn = [];

        foreach ($container->make(PublishedSheets::class)->published($store->product, $store->environment) as $sheet) {
            $scope = SheetStore::keyScopeOf($sheet['name']);

            if ($scope instanceof KeyScope && ! in_array($sheet['name'], $names, true)) {
                $withdrawn[] = $scope;
            }
        }

        return $withdrawn;
    }

    /**
     * The scope of the key source that `--scope` names. `product` names the product scope wherever
     * the source names that one, in whatever order it names its scopes; any other value, and
     * `product` where the source names no product scope, names the scope of the tenant with that
     * tenant part. A value no scope of the source answers to is refused, since its key sheet would
     * go out without keys.
     *
     * @param  iterable<KeyScope>  $scopes
     */
    private function namedScope(iterable $scopes, string $value): KeyScope
    {
        $listed = [...$scopes];

        foreach ($listed as $scope) {
            if ($scope->tenant === null && $value === 'product') {
                return $scope;
            }
        }

        foreach ($listed as $scope) {
            if ($scope->tenant === $value) {
                return $scope;
            }
        }

        throw new InvalidArgumentException('The key source names no scope "'.$value.'". --scope takes "product" for the product scope, or the tenant part of a scope the key source names.');
    }

    private function keySheet(KeyScope $scope, string $sheet): string
    {
        return $scope->tenant === null ? $sheet.' of the product scope' : $sheet.' of the tenant '.$scope->tenant;
    }
}
