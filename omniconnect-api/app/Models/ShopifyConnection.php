<?php

namespace App\Models;

/**
 * A Shopify store authorized for the app. business_id is NULL while the store waits to be
 * claimed (see ShopifyService::claimPendingConnection). Tokens are stored encrypted.
 * System code (webhooks, schedulers) must query with withoutGlobalScope('business').
 */
class ShopifyConnection extends TenantModel
{
    protected $hidden = ['access_token_encrypted', 'refresh_token_encrypted'];

    protected function casts(): array
    {
        return [
            'access_token_encrypted' => 'encrypted',
            'refresh_token_encrypted' => 'encrypted',
            'access_token_expires_at' => 'datetime',
            'refresh_token_expires_at' => 'datetime',
            'automations_exempt' => 'boolean',
            'product_sync_started_at' => 'datetime',
            'product_sync_progress_at' => 'datetime',
            'products_synced_at' => 'datetime',
            'order_sync_started_at' => 'datetime',
            'order_sync_progress_at' => 'datetime',
            'orders_synced_at' => 'datetime',
            'order_sync_count' => 'integer',
        ];
    }

    /** Claimed connection for a shop domain across tenants (most recent first). */
    public static function claimedForShop(string $shopDomain): ?self
    {
        return static::withoutGlobalScope('business')
            ->where('shop_domain', $shopDomain)
            ->whereNotNull('business_id')
            ->latest('created_at')
            ->first();
    }
}
