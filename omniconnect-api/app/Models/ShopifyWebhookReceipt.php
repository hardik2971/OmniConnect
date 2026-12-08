<?php

namespace App\Models;

/** Idempotency ledger: one row per Shopify webhook delivery id (X-Shopify-Webhook-Id). */
class ShopifyWebhookReceipt extends BaseModel
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['received_at' => 'datetime'];
    }
}
