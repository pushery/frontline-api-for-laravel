<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Sheets;

use Illuminate\Contracts\Config\Repository;
use Pushery\FrontlineApi\Contracts\TierSource;
use Pushery\FrontlineApi\Exceptions\InvalidSheetValue;
use Pushery\FrontlineApi\Routing\RouteChecks;
use Pushery\FrontlineApi\Routing\RouteDeclaration;
use Pushery\FrontlineApi\Routing\RouteDeclarations;
use stdClass;

/**
 * The body of the application's product sheet: the limits of its backend from the config, its tiers
 * from the tier source, and every route on the API host as its declaration resolves it, in the order
 * Laravel matches them.
 *
 * It refuses a body the gateway would refuse as a whole: no tier, a tier named twice, tiers that do
 * not all name the same limit classes, no API host or no route on it, a checked route or an
 * operation whose class no tier names, a setting that would write a number the gateway does not
 * take, as RouteDeclarations::settingRefusals() names it, what RouteChecks::refusals() names in a
 * route, and the conflicts RouteDeclarations::conflicts() names.
 *
 * @internal
 */
final readonly class ProductSheetBody
{
    /**
     * The most requests forwarded at once while the config names no other number.
     */
    public const int DEFAULT_MAX_CONCURRENCY = 32;

    public function __construct(private Repository $config, private TierSource $tiers, private RouteDeclarations $declarations) {}

    /**
     * The members `backend`, `tiers` and `routes`, as ProductSheet::payload() takes them.
     *
     * @param  list<string>  $blocked  the names of the routes an operator has blocked
     */
    public function build(array $blocked = []): stdClass
    {
        $tiers = new stdClass;
        $classes = null;

        foreach ($this->tiers->tiers() as $tier) {
            $sheet = $tier->toSheet();
            $named = array_keys($sheet['limits']);
            sort($named);

            if (property_exists($tiers, $tier->name)) {
                throw InvalidSheetValue::because('product sheet', 'the tier source names the tier '.$tier->name.' twice');
            }

            if ($classes !== null && $named !== $classes) {
                throw InvalidSheetValue::because('product sheet', 'the tier '.$tier->name.' names the limit classes '.implode(', ', $named).', where the tiers before it name '.implode(', ', $classes));
            }

            $classes = $named;
            $tiers->{$tier->name} = $sheet;
        }

        if ($classes === null) {
            throw InvalidSheetValue::because('product sheet', 'the tier source names no tier, and the gateway takes no product sheet without one');
        }

        $body = new stdClass;
        $body->backend = [
            'max_concurrency' => $this->integer('frontline-api.backend.max_concurrency', self::DEFAULT_MAX_CONCURRENCY),
            'timeout_seconds' => $this->integer('frontline-api.declaration.timeout_seconds', RouteDeclarations::DEFAULT_TIMEOUT_SECONDS),
        ];
        $body->tiers = $tiers;

        // Without an API host no route is on it, and the refusal names the setting, not the routes.
        if ($this->declarations->host() === null) {
            throw InvalidSheetValue::because('product sheet', RouteDeclarations::NO_HOST.', and the gateway takes no product sheet without a route on it');
        }

        $declarations = $this->declarations->declarations();
        $conflicts = [...$this->declarations->settingRefusals(), ...array_merge(...array_map(RouteChecks::refusals(...), $declarations)), ...RouteDeclarations::conflicts($declarations)];

        if ($conflicts !== []) {
            throw InvalidSheetValue::because('product sheet', implode(' ', $conflicts));
        }

        $routes = array_map(
            static fn (RouteDeclaration $declaration): array => [...$declaration->entry, 'blocked' => in_array($declaration->entry['name'], $blocked, true)],
            $declarations,
        );

        if ($routes === []) {
            throw InvalidSheetValue::because('product sheet', 'no route on the API host is declared, and the gateway takes no product sheet without one');
        }

        foreach ($routes as $route) {
            if ($route['behavior'] === 'checked' && ! in_array($route['limit_class'], $classes, true)) {
                throw InvalidSheetValue::because('product sheet', 'the route '.$route['name'].' names the limit class '.($route['limit_class'] ?? 'none').', which no tier names');
            }

            foreach ($route['operations'] ?? [] as $operation) {
                if (! in_array($operation['limit_class'], $classes, true)) {
                    throw InvalidSheetValue::because('product sheet', 'the route '.$route['name'].' counts the operation '.$operation['name'].' under the limit class '.$operation['limit_class'].', which no tier names');
                }
            }
        }

        $body->routes = $routes;

        return $body;
    }

    private function integer(string $key, int $shipped): int
    {
        $value = $this->config->get($key);

        return is_int($value) ? $value : $shipped;
    }
}
