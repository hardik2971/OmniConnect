<?php

namespace App\Jobs\WooCommerce;

use App\Models\WoocommerceConnection;
use App\Services\WooCommerce\WooCommerceClient;
use App\Services\WooCommerce\WooCommerceException;
use App\Services\WooCommerce\WooCommerceService;
use App\Services\WooCommerce\WooCommerceSyncService;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Copies one page of products or orders, then queues the next page, so a large store never holds a worker
 * past its time limit. $run is the start time of the run: a page of an older run stops by itself.
 */
class SyncWooCommerceStore implements ShouldQueue
{
    use Queueable;

    private const PER_PAGE = 50;

    /** 10,000 products and as many orders. */
    private const MAX_PAGES = 200;

    /** How far back the first run reads orders. */
    private const FIRST_RUN_DAYS = 90;

    public int $tries = 3;

    public int $timeout = 80;

    public array $backoff = [20, 60];

    public function __construct(public string $businessId, public string $connectionId, public int $run, public string $phase = 'products', public int $page = 1) {}

    public function handle(WooCommerceClient $client, WooCommerceService $service, WooCommerceSyncService $sync): void
    {
        Tenant::run($this->businessId, function () use ($client, $service, $sync) {
            $c = $this->current();
            if (! $c) {
                return;
            }
            $started = CarbonImmutable::createFromTimestamp($this->run);
            if ($this->phase === 'products') {
                if ($this->page === 1) {
                    $c->update(['webhook_ids' => $service->ensureWebhooks($c)]);
                }
                $rows = $client->get($c, 'products', ['status' => 'publish', 'orderby' => 'id', 'order' => 'asc', 'per_page' => self::PER_PAGE, 'page' => $this->page]);
                foreach ($rows as $row) {
                    $sync->saveProduct($c, $row, $started);
                }
            } else {
                // Changes since the last run; ten minutes of overlap covers clocks that differ.
                $since = $c->last_synced_at ? ['modified_after' => $c->last_synced_at->subMinutes(10)] : ['after' => $started->subDays(self::FIRST_RUN_DAYS)];
                $rows = $client->get($c, 'orders', array_map(fn ($t) => $t->utc()->format('Y-m-d\TH:i:s'), $since)
                    + ['dates_are_gmt' => 'true', 'orderby' => 'id', 'order' => 'asc', 'per_page' => self::PER_PAGE, 'page' => $this->page]);
                foreach ($rows as $row) {
                    $sync->saveOrder($c, $row, false);
                }
            }

            $last = count($rows) < self::PER_PAGE;
            $capped = ! $last && $this->page >= self::MAX_PAGES;
            $c->update(['sync_progress_at' => now()]);
            if (! $last && ! $capped) {
                self::dispatch($this->businessId, $this->connectionId, $this->run, $this->phase, $this->page + 1);
            } elseif ($this->phase === 'products') {
                if (! $capped) {
                    $sync->removeUnseen($c, $started);
                }
                self::dispatch($this->businessId, $this->connectionId, $this->run, 'orders');
            } else {
                $c->update(['sync_status' => 'idle', 'last_synced_at' => $started]);
            }
        });
    }

    private function current(): ?WoocommerceConnection
    {
        $c = WoocommerceConnection::query()->find($this->connectionId);

        return $c && $c->sync_status === 'running' && $c->sync_started_at?->timestamp === $this->run ? $c : null;
    }

    public function failed(?\Throwable $e): void
    {
        Tenant::run($this->businessId, fn () => $this->current()?->update([
            'sync_status' => 'failed',
            'sync_error' => $e instanceof WooCommerceException ? mb_substr($e->getMessage(), 0, 500) : 'The sync stopped before it finished. Try again.',
        ]));
    }
}
