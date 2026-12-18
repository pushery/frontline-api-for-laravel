<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Sheets;

use DateTimeInterface;
use Pushery\FrontlineApi\Support\SheetValue;

/**
 * What every rule sheet states about itself: the product and the environment it is for, its place
 * in the order of publications, and the span in which it counts.
 *
 * A gateway refuses a sheet for another product or environment than its own, a sequence that is
 * not higher than the last one it accepted, and a sheet that claims to count longer than seven days.
 *
 * @internal
 */
final readonly class SheetHeader
{
    /**
     * The longest a sheet counts after it is issued: seven days.
     */
    public const int LONGEST_LIFETIME_SECONDS = 604800;

    /**
     * The product name of the key prefix, 2 to 10 letters a-z.
     */
    public string $product;

    /**
     * `live` or `test`.
     */
    public string $environment;

    /**
     * The sheet's place in the order of publications, from 1 up to the largest integer JSON, PHP
     * and Go read alike.
     */
    public int $sequence;

    /**
     * When the sheet was built, as a sheet writes a time: UTC, whole seconds and a `Z`.
     */
    public string $issuedAt;

    /**
     * When the sheet stops counting, written like the time it was issued.
     */
    public string $expiresAt;

    public function __construct(string $product, string $environment, int $sequence, DateTimeInterface $issuedAt, DateTimeInterface $expiresAt)
    {
        $this->product = SheetValue::matching('sheet product', $product, SheetStore::PRODUCT, '2 to 10 letters a-z');
        $this->environment = SheetValue::matching('sheet environment', $environment, SheetStore::ENVIRONMENT, '"live" or "test"');
        $this->sequence = SheetValue::between('sheet sequence', $sequence, 1, SheetValue::LARGEST_INTEGER);
        $this->issuedAt = SheetValue::time('sheet issued_at', $issuedAt);
        $this->expiresAt = SheetValue::time('sheet expires_at', $expiresAt);

        SheetValue::between('sheet lifetime in seconds', $expiresAt->getTimestamp() - $issuedAt->getTimestamp(), 1, self::LONGEST_LIFETIME_SECONDS);
    }
}
