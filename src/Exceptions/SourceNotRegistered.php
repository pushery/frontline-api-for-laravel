<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Exceptions;

use RuntimeException;

/**
 * The application has not told the package where its keys or its tiers come from.
 */
final class SourceNotRegistered extends RuntimeException
{
    /**
     * @param  string  $source  what is missing, such as "key source"
     * @param  class-string  $contract  the interface the application implements
     * @param  string  $configKey  the config key that names the implementing class
     * @param  mixed  $configured  what the config key holds
     */
    public static function for(string $source, string $contract, string $configKey, mixed $configured): self
    {
        if ($configured === null) {
            return new self('No '.$source.' is registered. Set '.$configKey.' to a class that implements '.$contract.', or bind '.$contract.' in a service provider.');
        }

        $named = is_string($configured) ? $configured : 'a value of type '.get_debug_type($configured);

        return new self($configKey.' names '.$named.', which is not a class that implements '.$contract.'.');
    }

    /**
     * The configured class implements the contract, but the container builds another object from it.
     *
     * @param  class-string  $contract
     * @param  mixed  $resolved  whatever a binding of the class made the container return
     */
    public static function resolvedOther(string $configKey, string $class, string $contract, mixed $resolved): self
    {
        return new self($configKey.' names '.$class.', but the container builds '.get_debug_type($resolved).' from it, which does not implement '.$contract.'.');
    }
}
