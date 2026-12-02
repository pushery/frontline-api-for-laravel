<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Models\Concerns;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;

/**
 * A model the host can replace with a subclass of its own, named in the `models` map of the
 * package's config. A class there that does not extend the package's model is ignored.
 *
 * @phpstan-require-extends Model
 */
trait Replaceable
{
    /**
     * @return class-string<static>
     */
    public static function model(): string
    {
        $container = Container::getInstance();

        $models = $container->bound(Repository::class)
            ? $container->make(Repository::class)->get('frontline-api.models')
            : null;

        $configured = is_array($models) ? ($models[static::class] ?? null) : null;

        return is_string($configured) && is_subclass_of($configured, static::class)
            ? $configured
            : static::class;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function resolve(array $attributes = []): static
    {
        $class = static::model();

        return new $class($attributes);
    }
}
