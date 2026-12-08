<?php

namespace App\Models;

/** The "Shopify automations" add-on charge (Shopify AppSubscription) of a store. */
class ShopifyAddonSubscription extends TenantModel
{
    protected function casts(): array
    {
        return [
            'price_amount' => 'decimal:2',
            'is_test' => 'boolean',
            'current_period_end' => 'datetime',
            'activated_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }
}
