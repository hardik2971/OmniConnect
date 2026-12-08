<?php

namespace App\Models;

/** Per-business catalog checkout settings (payment methods, auto-collect, address capture). */
class CatalogCheckoutSetting extends TenantModel
{
    protected $table = 'catalog_checkout_settings';

    protected function casts(): array
    {
        return [
            'online_enabled' => 'boolean',
            'cod_enabled' => 'boolean',
            'auto_send_payment_link' => 'boolean',
            'collect_address' => 'boolean',
            'cod_confirmation_required' => 'boolean',
            'cod_max_amount' => 'decimal:2',
            'payment_link_expiry_hours' => 'integer',
        ];
    }
}
