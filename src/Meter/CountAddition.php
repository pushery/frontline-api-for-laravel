<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Meter;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;
use Override;

/**
 * The value an upsert gives the count of a row it finds: the count the row holds plus the count read
 * from the stream. The connection's grammar quotes the table and the column, and the count is an
 * integer, so the expression carries no text from outside the package. The column is named with its
 * table, which every engine reads as the count of the row that is already there.
 *
 * @internal
 */
final readonly class CountAddition implements Expression
{
    public function __construct(private string $table, private int $count) {}

    #[Override]
    public function getValue(Grammar $grammar): string
    {
        return $grammar->wrapTable($this->table).'.'.$grammar->wrap('count').' + '.$this->count;
    }
}
