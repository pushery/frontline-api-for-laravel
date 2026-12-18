<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Testing;

use Override;
use Pushery\FrontlineApi\Contracts\KeySource;
use Pushery\FrontlineApi\Exceptions\InvalidSheetValue;
use Pushery\FrontlineApi\Keys\Key;
use Pushery\FrontlineApi\Keys\KeyScope;

/**
 * A key source that holds its keys in memory, for tests that publish without a database.
 *
 * ```php
 * $source = InMemoryKeySource::make()->with(KeyScope::product(), $key);
 * ```
 */
final readonly class InMemoryKeySource implements KeySource
{
    /**
     * @param  list<array{scope: KeyScope, keys: list<Key>}>  $entries
     */
    private function __construct(private array $entries) {}

    public static function make(): self
    {
        return new self([]);
    }

    /**
     * A copy that also holds the keys of one scope.
     *
     * @throws InvalidSheetValue when the source holds the scope already
     */
    public function with(KeyScope $scope, Key ...$keys): self
    {
        foreach ($this->entries as $entry) {
            if ($entry['scope']->tenant === $scope->tenant) {
                throw InvalidSheetValue::because('scope', 'is in the source already; one scope has one key sheet');
            }
        }

        return new self([...$this->entries, ['scope' => $scope, 'keys' => array_values($keys)]]);
    }

    /**
     * @return list<KeyScope>
     */
    #[Override]
    public function scopes(): array
    {
        return array_column($this->entries, 'scope');
    }

    /**
     * @return list<Key>
     */
    #[Override]
    public function keys(KeyScope $scope): array
    {
        foreach ($this->entries as $entry) {
            if ($entry['scope']->tenant === $scope->tenant) {
                return $entry['keys'];
            }
        }

        return [];
    }
}
