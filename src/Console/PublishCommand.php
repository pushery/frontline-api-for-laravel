<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use Pushery\FrontlineApi\Contracts\KeySource;
use Pushery\FrontlineApi\Jobs\PublishesSheet;
use Pushery\FrontlineApi\Jobs\PublishKeySheet;
use Pushery\FrontlineApi\Jobs\PublishRuleSheet;
use Pushery\FrontlineApi\Keys\KeyScope;
use Pushery\FrontlineApi\Sheets\PublishedSheet;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Publishes the sheets at once, without the queue: the product sheet and the key sheet of every
 * scope, as a step of a deployment, or some of them. A sheet the store holds unchanged is left alone
 * unless `--force` asks for a new one, the way back from a damaged sheet.
 *
 * A failure is reported by its message, never with a trace, and fails the command once every other
 * sheet was tried.
 */
#[AsCommand(name: 'frontline:publish')]
final class PublishCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'frontline:publish
        {--product : Publish the product sheet only}
        {--keys : Publish the key sheets only}
        {--scope= : Publish the key sheet of one scope only: "product", or the tenant part of a tenant scope}
        {--force : Publish a sheet the store holds unchanged as well, under a new sequence}';

    /**
     * @var string
     */
    protected $description = 'Publish the product sheet and the key sheets at once, and say what went out';

    /**
     * One key sheet with `--scope`. Otherwise the product sheet first, unless only `--keys` is given,
     * then the key sheet of every scope of the key source, unless only `--product` is given. The
     * product sheet needs no key source, so a key source that cannot name its scopes is reported
     * after the product sheet was tried.
     */
    public function handle(Container $container): int
    {
        $scope = $this->option('scope');

        if (is_string($scope) && $scope !== '') {
            try {
                $named = $this->namedScope($container->make(KeySource::class)->scopes(), $scope);
            } catch (Throwable $exception) {
                $this->error(OutputFormatter::escape($exception->getMessage()));

                return self::FAILURE;
            }

            return $this->publish($container, new PublishKeySheet($named)) ? self::SUCCESS : self::FAILURE;
        }

        $product = $this->option('product') === true;
        $keys = $this->option('keys') === true;
        $succeeded = true;

        if ($product || ! $keys) {
            $succeeded = $this->publish($container, new PublishRuleSheet);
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

        return $succeeded ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Publishes one sheet and says what went out, or why it did not.
     */
    private function publish(Container $container, PublishesSheet $job): bool
    {
        $job->force = $this->option('force') === true;
        $sheet = $job instanceof PublishKeySheet ? $this->keySheet($job->scope) : 'The product sheet';

        try {
            $published = $container->call($job->handle(...));
        } catch (Throwable $exception) {
            $this->error(OutputFormatter::escape($sheet.' was not published: '.$exception->getMessage()));

            return false;
        }

        $this->line(OutputFormatter::escape($published instanceof PublishedSheet
            ? $sheet.' went out under the sequence '.$published->sequence.', '.$published->bytes.' bytes.'
            : $sheet.' stands unchanged in the store; --force publishes it again.'));

        return true;
    }

    /**
     * The scope of the key source that `--scope` names. `product` names the product scope where the
     * source names that one; any other value, and `product` where the source keeps a scope per
     * tenant, names the scope of the tenant with that tenant part. A value no scope of the source
     * answers to is refused, since its key sheet would go out without keys.
     *
     * @param  iterable<KeyScope>  $scopes
     */
    private function namedScope(iterable $scopes, string $value): KeyScope
    {
        foreach ($scopes as $scope) {
            if (($scope->tenant ?? 'product') === $value) {
                return $scope;
            }
        }

        throw new InvalidArgumentException('The key source names no scope "'.$value.'". --scope takes "product" for the scope of the whole product, or the tenant part of a scope the key source names.');
    }

    private function keySheet(KeyScope $scope): string
    {
        return $scope->tenant === null ? 'The key sheet of the product scope' : 'The key sheet of the tenant '.$scope->tenant;
    }
}
