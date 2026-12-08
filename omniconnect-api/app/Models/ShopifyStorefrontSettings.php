<?php

namespace App\Models;

/** Storefront WhatsApp widget settings (kept for the theme-app-extension rebuild; no routes mounted). */
class ShopifyStorefrontSettings extends TenantModel
{
    protected $table = 'shopify_storefront_settings';

    protected function casts(): array
    {
        return [
            'widget_enabled' => 'boolean',
            'popup_enabled' => 'boolean',
            'popup_delay_seconds' => 'integer',
            'last_seen_at' => 'datetime',
        ];
    }
}
