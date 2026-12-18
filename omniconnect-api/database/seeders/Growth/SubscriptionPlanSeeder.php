<?php

namespace Database\Seeders\Growth;

use App\Models\SubscriptionPlan;
use App\Services\Subscriptions\PlanCatalog;
use Illuminate\Database\Seeder;

/**
 * The plan catalogue: every tier of config/plans.php (starter, pro, enterprise), monthly and yearly.
 * Canonical values overwrite stored ones; retired (plan_name, cycle) rows are removed.
 * A price or gateway id that isn't set is stored as null: that tier can't be bought that way.
 */
class SubscriptionPlanSeeder extends Seeder
{
    public static function canonical(): array
    {
        $rows = [];
        foreach (array_keys(PlanCatalog::tiers()) as $tier) {
            foreach (PlanCatalog::BILLING_CYCLES as $cycle) {
                $rows[] = [
                    'plan_name' => $tier,
                    'billing_cycle' => $cycle,
                    'display_name' => $cycle === 'annual' ? 'Yearly' : 'Monthly',
                    'amount' => PlanCatalog::price($tier, $cycle, 'INR'),
                    'amount_usd_cents' => PlanCatalog::price($tier, $cycle, 'USD'),
                    'amount_eur_cents' => PlanCatalog::price($tier, $cycle, 'EUR'),
                    'creem_product_id_usd' => PlanCatalog::gatewayId($tier, $cycle, 'creem', 'USD'),
                    'creem_product_id_eur' => PlanCatalog::gatewayId($tier, $cycle, 'creem', 'EUR'),
                    'razorpay_plan_id' => PlanCatalog::gatewayId($tier, $cycle, 'razorpay'),
                    'total_count' => $cycle === 'annual' ? PlanCatalog::ANNUAL_TOTAL_COUNT : PlanCatalog::MONTHLY_TOTAL_COUNT,
                    'entitlements' => self::storedEntitlements($tier),
                    'feature_highlights' => $tier === PlanCatalog::DEFAULT_TIER ? PlanCatalog::featureHighlights() : PlanCatalog::tierHighlights($tier),
                    'is_active' => true,
                ] + PlanCatalog::connectorLimits($tier);
            }
        }

        return $rows;
    }

    /** Limits, features and channel types (chatbot node types are always read from the catalogue). */
    public static function storedEntitlements(string $tier): array
    {
        $e = PlanCatalog::tierEntitlements($tier);
        unset($e['chatbot_node_types']);

        return $e;
    }

    public function run(): void
    {
        $keep = [];
        foreach (self::canonical() as $plan) {
            $row = SubscriptionPlan::query()->updateOrCreate(
                ['plan_name' => $plan['plan_name'], 'billing_cycle' => $plan['billing_cycle']],
                $plan
            );
            $keep[] = $row->id;
        }
        SubscriptionPlan::query()->whereNotIn('id', $keep)->delete();
    }
}
