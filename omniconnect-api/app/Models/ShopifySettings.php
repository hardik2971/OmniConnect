<?php

namespace App\Models;

/** Per-business Shopify automation toggles + abandoned-cart delay. */
class ShopifySettings extends TenantModel
{
    protected $table = 'shopify_settings';

    protected function casts(): array
    {
        return [
            'order_confirmation_enabled' => 'boolean',
            'shipment_enabled' => 'boolean',
            'cod_enabled' => 'boolean',
            'abandoned_cart_enabled' => 'boolean',
            'order_in_progress_enabled' => 'boolean',
            'order_on_hold_enabled' => 'boolean',
            'order_delivered_enabled' => 'boolean',
            'payment_pending_enabled' => 'boolean',
            'payment_received_enabled' => 'boolean',
            'abandoned_cart_delay_minutes' => 'integer',
        ];
    }
}
