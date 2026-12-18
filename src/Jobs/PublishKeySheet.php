<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Jobs;

use Generator;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Support\Facades\Date;
use Override;
use Pushery\FrontlineApi\Contracts\KeySource;
use Pushery\FrontlineApi\Exceptions\SheetTooLarge;
use Pushery\FrontlineApi\Jobs\Concerns\EndsItsUniqueLock;
use Pushery\FrontlineApi\Keys\Key;
use Pushery\FrontlineApi\Keys\KeyScope;
use Pushery\FrontlineApi\Sheets\KeySheet;
use Pushery\FrontlineApi\Sheets\SheetHeader;
use Pushery\FrontlineApi\Signing\PayloadType;
use Pushery\FrontlineApi\Signing\SigningKey;

/**
 * Publishes the key sheet of one scope from the key source: the product scope, or one tenant's.
 * A key the source no longer returns, as after a revocation, is missing from the next sheet, and so
 * is a key whose `not_after` has passed. The keys are written one at a time as the source yields
 * them.
 *
 * A sheet larger than a gateway loads is not published: the build stops at the 100,001st key, and
 * an envelope of more than 40,000,000 bytes is refused before the sheet takes a sequence. The sheet
 * in effect then stays, its record notes the refusal, and the job fails with a SheetTooLarge that
 * names the sheet.
 *
 * Two jobs of one scope wait in the queue as one: a second one dispatched while the first waits is
 * dropped, for five minutes at most, and one dispatched while the first runs waits up to 30 seconds
 * for its lock and publishes what changed meanwhile. Should the first run longer, the second fails
 * before it takes the lock, and the net of the next minute publishes the change, so no change made
 * during a run is lost.
 */
final class PublishKeySheet extends PublishesSheet implements ShouldBeUniqueUntilProcessing
{
    use EndsItsUniqueLock;

    /**
     * The keys the last build of the content wrote.
     */
    private int $keys = 0;

    public function __construct(public KeyScope $scope) {}

    public function uniqueId(): string
    {
        return $this->scope->sheetName();
    }

    protected function sheet(): string
    {
        return $this->scope->sheetName();
    }

    protected function payloadType(): PayloadType
    {
        return PayloadType::KeySheet;
    }

    protected function content(Container $container): string
    {
        $this->keys = 0;

        return KeySheet::keyList($this->scope, $this->current($container->make(KeySource::class)->keys($this->scope), Date::now()->utc()->format('Y-m-d\TH:i:s\Z')));
    }

    protected function payload(SheetHeader $header, string $content): string
    {
        return KeySheet::assemble($header, $this->scope, $content);
    }

    #[Override]
    protected function keyCount(): int
    {
        return $this->keys;
    }

    #[Override]
    protected function refuseOversized(SheetHeader $largest, string $content, SigningKey $key, ?SigningKey $next): void
    {
        KeySheet::refuseEnvelope($this->scope, KeySheet::envelopeBytes($largest, $this->scope, $content, $key, $next));
    }

    /**
     * The keys whose `not_after` lies after now, compared as the RFC 3339 times both are, up to the
     * most a key sheet lists.
     *
     * @param  iterable<Key>  $keys
     * @return Generator<int, Key>
     *
     * @throws SheetTooLarge
     */
    private function current(iterable $keys, string $now): Generator
    {
        foreach ($keys as $key) {
            if ($key->notAfter <= $now) {
                continue;
            }

            if (++$this->keys > KeySheet::LARGEST_KEY_COUNT) {
                throw SheetTooLarge::keys($this->scope);
            }

            yield $key;
        }
    }
}
