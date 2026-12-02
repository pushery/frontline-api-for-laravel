<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Health;

/**
 * The answer of one health check: its name, its verdict, and a line that says what is the matter
 * and what to do about it.
 */
final readonly class HealthResult
{
    public function __construct(public string $check, public HealthStatus $status, public string $message) {}
}
