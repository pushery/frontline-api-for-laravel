<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Jobs\Concerns;

use Pushery\FrontlineApi\Sheets\SheetStore;
use Pushery\FrontlineApi\Status\GatewayReport;
use Throwable;

/**
 * Reads the highest sequence the gateways of the product report, which every message the package
 * publishes has to stay above.
 *
 * @internal
 */
trait ReadsGatewayReports
{
    /**
     * The gateway of the product that reports the highest sequence, of the product sheet or of the
     * heartbeat it holds, with that sequence, or null while none reports one. A report that cannot
     * be read stops nothing: the store's index still refuses a sheet below its own, and a store
     * that cannot be reached fails the publication at the store, after the copy of a sheet went to
     * the disk. A heartbeat has no copy.
     *
     * @return array{string, int}|null
     */
    private function highestReported(SheetStore $store): ?array
    {
        try {
            $reports = $store->reports();
        } catch (Throwable) {
            return null;
        }

        $highest = null;

        foreach ($reports as $gateway => $json) {
            $report = GatewayReport::read((string) $gateway, $json, $store->product, $store->environment);
            $sequence = max($report->productSheet ?? 0, $report->heartbeat ?? 0);

            if ($sequence > ($highest[1] ?? 0)) {
                $highest = [(string) $gateway, $sequence];
            }
        }

        return $highest;
    }
}
