<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Tiers;

use Pushery\FrontlineApi\Exceptions\InvalidSheetValue;
use Pushery\FrontlineApi\Support\SheetValue;

/**
 * A tier: the limits a key or a tenant on it gets, per limit class, and its priority under
 * overload.
 */
final readonly class Tier
{
    public string $name;

    /**
     * 0 to 9: the order in which the gateway will refuse requests under overload, the lower
     * priority first, once it refuses by tier. Until then it refuses every tier alike.
     */
    public int $priority;

    /**
     * The limits by class, each class once.
     *
     * @var list<ClassLimits>
     */
    public array $limits;

    /**
     * @param  string  $name  a lower-case letter followed by up to 31 characters of a-z, 0-9 and `_`
     *
     * @throws InvalidSheetValue when the name is of another form, the priority lies outside 0 to 9, or the tier names no limit class or one twice
     */
    public function __construct(string $name, int $priority, ClassLimits ...$limits)
    {
        $this->name = SheetValue::name('tier name', $name);
        $this->priority = SheetValue::between('tier '.$this->name.' priority', $priority, 0, 9);

        $list = array_values($limits);
        $classes = array_map(static fn (ClassLimits $limit): string => $limit->class, $list);

        if ($list === []) {
            throw InvalidSheetValue::because('tier '.$this->name, 'names no limit class');
        }

        if (count(array_unique($classes)) !== count($classes)) {
            throw InvalidSheetValue::because('tier '.$this->name, 'names a limit class twice');
        }

        $this->limits = $list;
    }

    /**
     * The tier as a product sheet writes it under its name in `tiers`.
     *
     * @return array{priority: int, limits: array<string, array{key: array{per_minute: int, per_second: int, writes_per_minute: int, concurrency: int}|null, tenant: array{per_minute: int, per_second: int, writes_per_minute: int, concurrency: int}|null}>}
     */
    public function toSheet(): array
    {
        $limits = [];

        foreach ($this->limits as $limit) {
            $limits[$limit->class] = $limit->toSheet();
        }

        return ['priority' => $this->priority, 'limits' => $limits];
    }
}
