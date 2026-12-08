<?php

namespace App\Services\Shopify;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only view of platform plans billed through Shopify. The `subscriptions` table is owned
 * by the subscriptions module (E1) and may not exist (or may lack the Shopify columns), so every
 * lookup is guarded and simply answers "no plan" when it can't tell.
 */
class ShopifyPlanLookup
{
    private static ?bool $available = null;

    private static function available(): bool
    {
        if (self::$available === null || app()->runningUnitTests()) {
            try {
                self::$available = Schema::hasTable('subscriptions')
                    && Schema::hasColumn('subscriptions', 'provider')
                    && Schema::hasColumn('subscriptions', 'business_id')
                    && Schema::hasColumn('subscriptions', 'status');
            } catch (\Throwable) {
                self::$available = false;
            }
        }

        return self::$available;
    }

    /** An ACTIVE/AUTHENTICATED plan billed through Shopify (it then carries the automations). */
    public static function hasActiveShopifyPlan(string $businessId): bool
    {
        if (! self::available()) {
            return false;
        }

        return DB::table('subscriptions')
            ->where('business_id', $businessId)
            ->where('provider', 'shopify')
            ->whereIn('status', ['active', 'authenticated'])
            ->exists();
    }

    /** Shop domain of a live plan billed through a store other than $keepShop, or null. */
    public static function liveShopifyPlanShop(string $businessId, ?string $keepShop = null): ?string
    {
        if (! self::available()) {
            return null;
        }
        $hasDomain = Schema::hasColumn('subscriptions', 'shopify_shop_domain');
        if ($keepShop && ! $hasDomain) {
            return null; // can't tell which store bills the plan
        }
        $query = DB::table('subscriptions')
            ->where('business_id', $businessId)
            ->where('provider', 'shopify')
            ->whereIn('status', ShopifyConfig::LIVE_PLAN_STATUSES);
        if ($keepShop && $hasDomain) {
            $query->where(fn ($q) => $q->whereNull('shopify_shop_domain')->orWhere('shopify_shop_domain', '!=', $keepShop));
        }
        $row = $query->first();
        if (! $row) {
            return null;
        }

        return $hasDomain ? ($row->shopify_shop_domain ?: 'your Shopify store') : 'your Shopify store';
    }
}
