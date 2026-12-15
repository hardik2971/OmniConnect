<?php

namespace App\Jobs\WooCommerce;

use App\Models\WoocommerceConnection;
use App\Services\WooCommerce\WooCommerceSyncService;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** One delivery from the store, already checked against its signature. */
class ProcessWooCommerceWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public array $backoff = [15, 60];

    public function __construct(public string $businessId, public string $connectionId, public string $topic, public array $payload) {}

    public function handle(WooCommerceSyncService $sync): void
    {
        Tenant::run($this->businessId, function () use ($sync) {
            if (! $c = WoocommerceConnection::query()->find($this->connectionId)) {
                return;
            }
            match ($this->topic) {
                'order.created', 'order.updated' => $sync->saveOrder($c, $this->payload, true),
                'product.created', 'product.updated' => $sync->saveProduct($c, $this->payload),
                'product.deleted' => empty($this->payload['id']) ? null : $sync->removeProduct($c, $this->payload['id']),
                default => null,
            };
        });
    }
}
