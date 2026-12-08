<?php

namespace App\Models;

/** Per-business catalog-order notification toggles (absent row = defaults). */
class CatalogOrderSetting extends TenantModel
{
    protected $table = 'catalog_order_settings';

    protected function casts(): array
    {
        return [
            'order_placed_enabled' => 'boolean',
            'order_processing_enabled' => 'boolean',
            'order_completed_enabled' => 'boolean',
            'order_cancelled_enabled' => 'boolean',
            'payment_link_enabled' => 'boolean',
            'payment_received_enabled' => 'boolean',
            'refund_enabled' => 'boolean',
        ];
    }
}
