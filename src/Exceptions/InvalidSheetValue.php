<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Exceptions;

use InvalidArgumentException;

/**
 * A value a rule sheet cannot carry.
 *
 * The gateway refuses a sheet as a whole when one of its values breaks the protocol, and keeps the
 * sheet it had. This exception refuses the value where it enters the package instead, naming the
 * field it belongs to.
 */
final class InvalidSheetValue extends InvalidArgumentException
{
    public static function because(string $field, string $reason): self
    {
        return new self('Invalid '.$field.': '.$reason.'.');
    }
}
