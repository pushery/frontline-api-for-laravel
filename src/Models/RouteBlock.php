<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Models;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Model;
use Override;
use Pushery\FrontlineApi\Models\Concerns\Replaceable;
use Pushery\FrontlineApi\Models\Concerns\StoresTimesInUtc;

/**
 * A route on the API host an operator blocked without a deployment: the gateway answers it with
 * `503` and the code `route_blocked`, a stealth route with the `404` of an unknown path.
 *
 * `php artisan frontline:block` writes a block and `frontline:unblock` deletes it, and each publishes
 * the product sheet at once. A block names its route by name, so it outlives the route: the name
 * stays blocked until it is unblocked, also while no route carries it.
 *
 * @property string $route
 * @property string $reason
 * @property DateTimeImmutable $blocked_at
 */
class RouteBlock extends Model
{
    use Replaceable;
    use StoresTimesInUtc;

    /**
     * The longest reason a block keeps.
     */
    public const int REASON_LENGTH = 255;

    /**
     * @var bool
     */
    public $timestamps = false;

    /**
     * @var string
     */
    protected $table = 'frontline_route_blocks';

    /**
     * @var list<string>
     */
    protected $fillable = ['route', 'reason', 'blocked_at'];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return ['blocked_at' => 'immutable_datetime'];
    }
}
