<?php

namespace App\Services\Shopify;

use App\Models\ShopifyConnection;

/**
 * WhatsApp catalog orders for products synced from the merchant's Shopify store
 * (retailer id "shopify_<country>_<productId>_<variantId>") must be paid in Shopify checkout,
 * so they get a cart permalink instead of an in-app payment request. Used by the orders module.
 */
class ShopifyCatalogCheckoutService
{
    public static function variantIdOf(?string $retailerId): ?string
    {
        return preg_match(ShopifyConfig::CATALOG_RETAILER_ID_RE, (string) $retailerId, $m) ? $m[2] : null;
    }

    /**
     * @param  array<int, array{retailer_id: ?string, quantity: int|string}>  $items
     * @return array{link: ?string}|null null = not a Shopify catalog order; link null = mixed cart
     */
    public function resolve(string $businessId, array $items): ?array
    {
        $lines = array_map(fn ($i) => [
            'variant' => self::variantIdOf($i['retailer_id'] ?? null),
            'quantity' => (int) ($i['quantity'] ?? 0),
        ], $items);
        if (! array_filter($lines, fn ($l) => $l['variant'])) {
            return null;
        }
        $connection = ShopifyConnection::withoutGlobalScope('business')->where('business_id', $businessId)->first();
        if (! $connection) {
            return null;
        }
        foreach ($lines as $l) {
            if (! $l['variant'] || $l['quantity'] <= 0) {
                return ['link' => null];
            }
        }
        $cart = implode(',', array_map(fn ($l) => $l['variant'].':'.$l['quantity'], $lines));

        return ['link' => "https://{$connection->shop_domain}/cart/{$cart}"];
    }
}
