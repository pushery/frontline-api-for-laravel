<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Exceptions;

use InvalidArgumentException;

/**
 * An entry of the meter stream that is no meter batch this package reads.
 *
 * The message names the rule the entry breaks. Of the values the entry holds it names only the
 * protocol, and that only as a whole number, since an entry the package cannot read may carry
 * anything in its other fields, an address or a key included.
 *
 * Only the job that reads the meter stream meets it: it drops the entry and records the message as
 * the reason, so no application has one to catch.
 *
 * @internal
 */
final class MeterBatchRefused extends InvalidArgumentException
{
    public static function because(string $rule): self
    {
        return new self(ucfirst($rule).'.');
    }
}
