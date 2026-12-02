<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Jobs;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Pushery\FrontlineApi\Jobs\Concerns\EndsItsUniqueLock;
use Pushery\FrontlineApi\Models\RouteBlock;
use Pushery\FrontlineApi\Sheets\ProductSheet;
use Pushery\FrontlineApi\Sheets\ProductSheetBody;
use Pushery\FrontlineApi\Sheets\SheetHeader;
use Pushery\FrontlineApi\Signing\PayloadType;
use Pushery\FrontlineApi\Support\SheetJson;
use stdClass;

/**
 * Publishes the application's product sheet: the routes of the API host, the tiers and the limits of
 * the backend. A route an operator blocked with `frontline:block` is marked `blocked`.
 *
 * A sheet whose envelope would hold more than 40,000,000 bytes, the most a gateway loads, is not
 * published: it is refused before it takes a sequence, the sheet in effect stays, its record notes
 * the refusal, and the job fails with a SheetTooLarge that names the sheet.
 *
 * Two jobs wait in the queue as one: a second one dispatched while the first waits is dropped, for
 * five minutes at most, and one dispatched while the first runs waits and publishes what changed
 * meanwhile.
 */
final class PublishRuleSheet extends PublishesSheet implements ShouldBeUniqueUntilProcessing
{
    use EndsItsUniqueLock;

    /**
     * The name of the product sheet in the store.
     */
    public const string SHEET = 'product';

    private ?stdClass $body = null;

    public function uniqueId(): string
    {
        return self::SHEET;
    }

    protected function sheet(): string
    {
        return self::SHEET;
    }

    protected function payloadType(): PayloadType
    {
        return PayloadType::ProductSheet;
    }

    protected function content(Container $container): string
    {
        $this->body = $container->make(ProductSheetBody::class)->build($this->blockedRoutes());

        return SheetJson::encode($this->body);
    }

    protected function payload(SheetHeader $header, string $content): string
    {
        return ProductSheet::payload($header, $this->body ?? new stdClass);
    }

    /**
     * The names an operator blocked with `frontline:block`.
     *
     * @return list<string>
     */
    private function blockedRoutes(): array
    {
        return array_values(array_filter(RouteBlock::model()::query()->pluck('route')->all(), is_string(...)));
    }
}
