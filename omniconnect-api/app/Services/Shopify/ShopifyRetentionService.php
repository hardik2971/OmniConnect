<?php

namespace App\Services\Shopify;

use App\Models\ShopifyAbandonedCheckout;
use App\Models\ShopifyConnection;
use App\Models\ShopifyOrder;
use App\Models\ShopifyWebhookReceipt;
use Illuminate\Support\Facades\Log;

/**
 * Data-retention sweep (port of shopify-retention.service.ts): customer records older than
 * RETENTION_DAYS, unclaimed connections older than 24h, old webhook receipts; also renews
 * expiring refresh tokens. Cross-tenant (scheduler).
 */
class ShopifyRetentionService
{
    public function __construct(private ShopifyService $shopify) {}

    private function purge(string $model): int
    {
        $cutoff = now()->subDays(ShopifyConfig::RETENTION_DAYS);
        $deleted = 0;
        for ($batch = 0; $batch < ShopifyConfig::RETENTION_MAX_BATCHES; $batch++) {
            $ids = $model::withoutGlobalScope('business')->where('created_at', '<', $cutoff)
                ->limit(ShopifyConfig::RETENTION_BATCH_LIMIT)->pluck('id');
            if ($ids->isEmpty()) {
                return $deleted;
            }
            $deleted += $model::withoutGlobalScope('business')->whereIn('id', $ids)->delete();
            if ($ids->count() < ShopifyConfig::RETENTION_BATCH_LIMIT) {
                return $deleted;
            }
        }
        Log::warning('[shopify-retention] batch cap reached — remainder deferred to next sweep', ['model' => $model, 'deleted' => $deleted]);

        return $deleted;
    }

    public function run(): array
    {
        $result = [
            'orders' => $this->purge(ShopifyOrder::class),
            'abandoned_checkouts' => $this->purge(ShopifyAbandonedCheckout::class),
            'pending_connections' => ShopifyConnection::withoutGlobalScope('business')->whereNull('business_id')
                ->where('updated_at', '<', now()->subHours(ShopifyConfig::PENDING_CONNECTION_TTL_HOURS))->delete(),
            'webhook_receipts' => ShopifyWebhookReceipt::query()->where('received_at', '<', now()->subDays(30))->delete(),
            'renewed_tokens' => $this->shopify->renewExpiringRefreshTokens(),
        ];
        if (array_sum($result) > 0) {
            Log::info('[shopify-retention] purge complete', $result);
        }

        return $result;
    }
}
