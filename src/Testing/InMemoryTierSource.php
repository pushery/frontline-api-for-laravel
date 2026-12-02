<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Testing;

use Override;
use Pushery\FrontlineApi\Contracts\TierSource;
use Pushery\FrontlineApi\Tiers\Tier;

/**
 * A tier source that holds its tiers in memory, for tests that publish without a database.
 *
 * ```php
 * $source = new InMemoryTierSource(new Tier('standard', 2, new ClassLimits('default', new Counter(120, 10, 60, 8))));
 * ```
 */
final readonly class InMemoryTierSource implements TierSource
{
    /**
     * @var list<Tier>
     */
    private array $tiers;

    public function __construct(Tier ...$tiers)
    {
        $this->tiers = array_values($tiers);
    }

    /**
     * @return list<Tier>
     */
    #[Override]
    public function tiers(): array
    {
        return $this->tiers;
    }
}
