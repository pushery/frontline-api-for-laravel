<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Exceptions;

use RuntimeException;

/**
 * A sheet whose sequence is not above the highest one a gateway of the product reports.
 *
 * Every sheet and the heartbeat take their sequence from one counter, and a gateway refuses a sheet
 * below the sequence it accepted under the sheet's name. The counter falls behind the gateways when
 * the database is restored from an older backup while the store lost its index as well, and a
 * clock had run ahead before. The package refuses to publish such a sheet: it writes nothing to the
 * object storage or the store, and the record of the sheet in effect notes the refusal for the
 * health check `sheets`.
 */
final class SequenceBelowGateways extends RuntimeException
{
    public static function reported(string $sheet, int $sequence, string $gateway, int $reported): self
    {
        return new self('The gateway "'.$gateway.'" reports the sequence '.$reported.', and the sheet "'.$sheet.'" would go out under '.$sequence.', which every gateway refuses as older. Move the counter in frontline_sequences past '.$reported.', then publish again.');
    }
}
