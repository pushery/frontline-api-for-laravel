<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Health;

/**
 * The verdict of a health check.
 */
enum HealthStatus: string
{
    case Ok = 'ok';
    case Warning = 'warning';
    case Failed = 'failed';
}
