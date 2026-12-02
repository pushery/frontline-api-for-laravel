<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Jobs;

use DateInterval;
use DateTimeImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Override;
use Pushery\FrontlineApi\Jobs\Concerns\EndsItsUniqueLock;
use Pushery\FrontlineApi\Keys\KeyScope;
use Pushery\FrontlineApi\Sheets\KeySheet;
use Pushery\FrontlineApi\Sheets\SheetHeader;
use Pushery\FrontlineApi\Sheets\SheetStore;
use Pushery\FrontlineApi\Signing\PayloadType;

/**
 * Withdraws the key sheet of a scope the key source no longer names, such as the scope of a tenant
 * that was deleted. It publishes the scope's key sheet without keys under a new sequence, so from
 * then on every key of the scope is unknown to the gateways, as after any revocation. The empty
 * sheet lives as long as the last sheet of the scope would have, and at least ten minutes, and it is
 * not renewed. Once it has expired, the job removes it from the store, its index, the object storage
 * and the record, and the heartbeat no longer names it.
 *
 * A scope that comes back gets its next sheet under the next sequence, above every sheet a gateway
 * holds.
 *
 * @phpstan-import-type Published from PublishesSheet
 */
final class WithdrawKeySheet extends PublishesSheet implements ShouldBeUniqueUntilProcessing
{
    use EndsItsUniqueLock;

    /**
     * The shortest lifetime of the empty sheet, in seconds.
     */
    public const int SHORTEST_LIFETIME_SECONDS = 600;

    public function __construct(public KeyScope $scope) {}

    public function uniqueId(): string
    {
        return 'withdraw:'.SheetStore::keySheetName($this->scope);
    }

    protected function sheet(): string
    {
        return SheetStore::keySheetName($this->scope);
    }

    protected function payloadType(): PayloadType
    {
        return PayloadType::KeySheet;
    }

    protected function content(Container $container): string
    {
        return KeySheet::keyList($this->scope, []);
    }

    protected function payload(SheetHeader $header, string $content): string
    {
        return KeySheet::assemble($header, $this->scope, $content);
    }

    #[Override]
    protected function withdraws(): bool
    {
        return true;
    }

    /**
     * The empty sheet lists no keys. Its envelope is a header and an empty list, far below what a
     * gateway loads, so it needs no bound of its own.
     */
    #[Override]
    protected function keyCount(): int
    {
        return 0;
    }

    /**
     * The end of the lifetime of the last sheet of the scope, and at least ten minutes after the
     * issue: by then the last sheet has expired in every gateway anyway.
     *
     * @param  Published|null  $last
     */
    #[Override]
    protected function expiresAt(DateTimeImmutable $issuedAt, DateTimeImmutable $lifetimeEnd, ?array $last): DateTimeImmutable
    {
        $shortest = $issuedAt->add(new DateInterval('PT'.self::SHORTEST_LIFETIME_SECONDS.'S'));
        $previous = $last['expires_at'] ?? null;

        return $previous !== null && $previous > $shortest ? $previous : $shortest;
    }
}
