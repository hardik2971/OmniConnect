<?php

namespace App\Services\Shopify;

use App\Models\ShopifySettings;

/** Automation toggles + abandoned-cart delay (port of shopify-settings.service.ts). Tenant context required. */
class ShopifySettingsService
{
    public const BOOLEAN_KEYS = [
        'order_confirmation_enabled', 'shipment_enabled', 'cod_enabled', 'abandoned_cart_enabled',
        'order_in_progress_enabled', 'order_on_hold_enabled', 'order_delivered_enabled',
        'payment_pending_enabled', 'payment_received_enabled',
    ];

    /** Effective settings — the stored row merged over the defaults. */
    public function get(): array
    {
        $row = ShopifySettings::query()->first();
        if (! $row) {
            return ShopifyConfig::SETTINGS_DEFAULTS;
        }
        $out = [];
        foreach (array_keys(ShopifyConfig::SETTINGS_DEFAULTS) as $key) {
            $out[$key] = $row->{$key};
        }

        return $out;
    }

    /** Patch only the provided (well-typed) fields, upserting the row. */
    public function update(array $patch): array
    {
        $clean = [];
        foreach (self::BOOLEAN_KEYS as $key) {
            if (array_key_exists($key, $patch) && is_bool($patch[$key])) {
                $clean[$key] = $patch[$key];
            }
        }
        if (isset($patch['abandoned_cart_delay_minutes']) && is_numeric($patch['abandoned_cart_delay_minutes'])) {
            $clean['abandoned_cart_delay_minutes'] = (int) min(
                ShopifyConfig::MAX_ABANDONED_CART_DELAY_MINUTES,
                max(ShopifyConfig::MIN_ABANDONED_CART_DELAY_MINUTES, round((float) $patch['abandoned_cart_delay_minutes']))
            );
        }

        $row = ShopifySettings::query()->first();
        if ($row) {
            $row->update($clean);
        } else {
            ShopifySettings::create(array_merge(ShopifyConfig::SETTINGS_DEFAULTS, $clean));
        }

        return $this->get();
    }
}
