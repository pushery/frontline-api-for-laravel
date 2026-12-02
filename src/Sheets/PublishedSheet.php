<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Sheets;

/**
 * A sheet a publication wrote to the store: its name, the sequence it took and the size of its
 * envelope in bytes.
 */
final readonly class PublishedSheet
{
    public function __construct(public string $name, public int $sequence, public int $bytes) {}
}
