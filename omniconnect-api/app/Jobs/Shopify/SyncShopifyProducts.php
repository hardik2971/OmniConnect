<?php

namespace App\Jobs\Shopify;

use App\Models\ShopifyConnection;
use App\Services\Shopify\ShopifyException;
use App\Services\Shopify\ShopifyProductService;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Copies one page of Shopify products, then queues the next. A page of an older run stops by itself. */
class SyncShopifyProducts implements ShouldQueue
{
    use Queueable;

    /** 10,000 products. */
    private const MAX_PAGES = 200;

    public int $tries = 3;

    public int $timeout = 80;

    public array $backoff = [20, 60];

    public function __construct(public string $businessId, public string $connectionId, public int $run, public ?string $after = null, public int $page = 1) {}

    public function handle(ShopifyProductService $products): void
    {
        Tenant::run($this->businessId, function () use ($products) {
            if (! $c = $this->current()) {
                return;
            }
            $started = CarbonImmutable::createFromTimestamp($this->run);
            [$rows, $next, $currency] = $products->page($c, $this->after);
            foreach ($rows as $row) {
                $products->save($c, $row, $currency, $started);
            }
            if ($next && $this->page < self::MAX_PAGES) {
                $c->update(['product_sync_progress_at' => now()]);
                self::dispatch($this->businessId, $this->connectionId, $this->run, $next, $this->page + 1);

                return;
            }
            if (! $next) {
                $products->removeUnseen($c, $started);
            }
            $c->update(['product_sync_status' => 'idle', 'products_synced_at' => $started]);
        });
    }

    private function current(): ?ShopifyConnection
    {
        $c = ShopifyConnection::query()->find($this->connectionId);

        return $c && $c->product_sync_status === 'running' && $c->product_sync_started_at?->timestamp === $this->run ? $c : null;
    }

    public function failed(?\Throwable $e): void
    {
        Tenant::run($this->businessId, fn () => $this->current()?->update(['product_sync_status' => 'failed',
            'product_sync_error' => $e instanceof ShopifyException ? mb_substr($e->getMessage(), 0, 500) : 'The sync stopped before it finished. Try again.']));
    }
}
