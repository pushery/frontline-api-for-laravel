<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Exceptions;

use Pushery\FrontlineApi\Keys\KeyScope;
use Pushery\FrontlineApi\Sheets\KeySheet;
use Pushery\FrontlineApi\Sheets\SheetStore;
use Pushery\FrontlineApi\Signing\Envelope;
use RuntimeException;

/**
 * A sheet larger than a gateway loads.
 *
 * A gateway refuses the envelope of any sheet of more than 40,000,000 bytes, and a key sheet of more
 * than 100,000 keys, with the reason `too_large`, and keeps the sheet in effect. The package refuses
 * to publish such a sheet instead: it takes no sequence for it and writes nothing to the store or
 * the object storage, and the record of the sheet in effect notes the refusal for the health check
 * `sheets`.
 */
final class SheetTooLarge extends RuntimeException
{
    /**
     * The key source yields more keys for the scope than a key sheet lists. The build stops at the
     * first key past the bound, so the message names the bound, not the count.
     */
    public static function keys(KeyScope $scope): self
    {
        return new self('The key sheet "'.SheetStore::keySheetName($scope).'" would list more than '.number_format(KeySheet::LARGEST_KEY_COUNT).' keys, the most a gateway loads. '.KeySheet::howToShrink($scope));
    }

    /**
     * The envelope of the key sheet would hold more bytes than a gateway loads. The bytes are
     * counted with the largest sequence a sheet can take, a few bytes above the envelope that would
     * go out.
     */
    public static function envelope(KeyScope $scope, int $bytes): self
    {
        return new self('The envelope of the key sheet "'.SheetStore::keySheetName($scope).'" would hold about '.number_format($bytes).' bytes, more than the '.number_format(Envelope::LARGEST_BYTES).' a gateway loads. '.KeySheet::howToShrink($scope));
    }

    /**
     * The envelope of a sheet of another kind, such as the product sheet, would hold more bytes
     * than a gateway loads, counted the same way.
     */
    public static function envelopeOf(string $sheet, int $bytes): self
    {
        return new self('The envelope of the sheet "'.$sheet.'" would hold about '.number_format($bytes).' bytes, more than the '.number_format(Envelope::LARGEST_BYTES).' a gateway loads.');
    }
}
