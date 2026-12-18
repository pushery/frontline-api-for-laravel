<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Exceptions;

use Pushery\FrontlineApi\Sheets\SheetSequence;
use RuntimeException;

/**
 * A sheet or a heartbeat whose sequence is not above the highest one a gateway of the product
 * reports.
 *
 * Every sheet and the heartbeat take their sequence from one counter, and a gateway refuses a sheet
 * below the sequence it accepted under the sheet's name, and a heartbeat below the one it holds. The
 * counter falls behind the gateways when the database is restored from an older backup while the
 * store lost its index as well, and a clock had run ahead before. The package refuses to publish
 * such a message: it writes nothing to the object storage or the store, and the record of a refused
 * sheet in effect notes the refusal for the health check `sheets`. The message names the number to
 * move the counter to, the reported sequence plus a day in milliseconds, which leaves room for the
 * key sheets published after the last heartbeat the gateway reports, whose sequences no report
 * names.
 */
final class SequenceBelowGateways extends RuntimeException
{
    public static function reported(string $sheet, int $sequence, string $gateway, int $reported): self
    {
        return new self('The gateway "'.$gateway.'" reports the sequence '.$reported.', and the sheet "'.$sheet.'" would go out under '.$sequence.', which every gateway refuses as older. Move the counter in frontline_sequences to '.($reported + SheetSequence::RESTORE_MARGIN_MILLISECONDS).', the reported sequence plus a day in milliseconds, then publish again.');
    }

    public static function heartbeat(int $sequence, string $gateway, int $reported): self
    {
        return new self('The gateway "'.$gateway.'" reports the sequence '.$reported.', and the heartbeat would go out under '.$sequence.', which is not above it. Move the counter in frontline_sequences to '.($reported + SheetSequence::RESTORE_MARGIN_MILLISECONDS).', the reported sequence plus a day in milliseconds, then publish again.');
    }
}
