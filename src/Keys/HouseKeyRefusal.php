<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Keys;

/**
 * Why a value is no key in the house format: one case per rule of `frontline-key/1`, in the order a
 * reader applies them. The values are the reasons the gateway counts, so an application that checks
 * a key itself can count its refusals under the same names.
 */
enum HouseKeyRefusal: string
{
    /**
     * Longer than the 111 bytes of the longest key.
     */
    case TooLong = 'too_long';

    /**
     * A character other than `A`–`Z`, `a`–`z`, `0`–`9` and `_`.
     */
    case InvalidCharacter = 'invalid_character';

    /**
     * Not four or five parts between the underscores.
     */
    case WrongPartCount = 'wrong_part_count';

    /**
     * A product that is not 2 to 10 letters `a`–`z`.
     */
    case InvalidProduct = 'invalid_product';

    /**
     * An environment other than `live` or `test`.
     */
    case UnknownEnvironment = 'unknown_environment';

    /**
     * A tenant that is not 1 to 32 characters `a`–`z` and `0`–`9`.
     */
    case InvalidTenant = 'invalid_tenant';

    /**
     * An identifier that is not 12 characters `a`–`z` and `0`–`9`.
     */
    case InvalidId = 'invalid_id';

    /**
     * A last part that is not the 43 characters of the secret and the 6 of the checksum.
     */
    case InvalidSecret = 'invalid_secret';

    /**
     * A checksum that is not the CRC-32 of everything before it.
     */
    case ChecksumMismatch = 'checksum_mismatch';
}
