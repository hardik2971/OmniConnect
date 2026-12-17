<?php

namespace App\Jobs\Shopify;

use App\Models\ShopifyConnection;
use App\Services\Shopify\ShopifyException;
use App\Services\Shopify\ShopifyOrderService;
use App\Services\Shopify\ShopifyThrottled;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Copies one page of past Shopify orders, then queues the next. When Shopify rate limits us the same
 * page is queued again after the wait it asks for. A page of an older run stops by itself.
 */
class SyncShopifyOrders implements ShouldQueue
{
    use Queueable;

    /** 5,000 orders. */
    private const MAX_PAGES = 250;

    /** Rate-limit waits in a row before giving up. */
    private const MAX_THROTTLES = 20;

    public int $tries = 3;

    public int $timeout = 80;

    public array $backoff = [20, 60];

    public function __construct(
        public string $businessId,
        public string $connectionId,
        public int $run,
        public ?string $after = null,
        public int $page = 1,
        public int $throttled = 0,
    ) {}

    public function handle(ShopifyOrderService $orders): void
    {
        Tenant::run($this->businessId, function () use ($orders) {
            if (! $c = $this->current()) {
                return;
            }
            try {
                [$rows, $next] = $orders->page($c, $this->after);
            } catch (ShopifyThrottled $e) {
                if ($this->throttled >= self::MAX_THROTTLES) {
                    throw $e;
                }
                $c->update(['order_sync_progress_at' => now()]);
                self::dispatch($this->businessId, $this->connectionId, $this->run, $this->after, $this->page, $this->throttled + 1)
                    ->delay(now()->addSeconds($e->retryAfter));

                return;
            }
            foreach ($rows as $row) {
                $orders->save($c, $row);
            }
            $c->update(['order_sync_count' => $c->order_sync_count + count($rows), 'order_sync_progress_at' => now()]);
            if ($next && $this->page < self::MAX_PAGES) {
                self::dispatch($this->businessId, $this->connectionId, $this->run, $next, $this->page + 1);

                return;
            }
            $c->update(['order_sync_status' => 'idle', 'orders_synced_at' => now()]);
        });
    }

    private function current(): ?ShopifyConnection
    {
        $c = ShopifyConnection::query()->find($this->connectionId);

        return $c && $c->order_sync_status === 'running' && $c->order_sync_started_at?->timestamp === $this->run ? $c : null;
    }

    public function failed(?\Throwable $e): void
    {
        Tenant::run($this->businessId, fn () => $this->current()?->update(['order_sync_status' => 'failed',
            'order_sync_error' => $e instanceof ShopifyException ? mb_substr($e->getMessage(), 0, 500) : 'The copy stopped before it finished. Try again.']));
    }
}
