<?php

namespace Database\Seeders\Growth;

use App\Models\SubscriptionPlan;
use App\Services\Subscriptions\PlanCatalog;
use Illuminate\Database\Seeder;

/**
 * The plan catalogue: one plan ("pro"), monthly or yearly (port of subscription-plan.seeder).
 * Canonical values overwrite stored ones; retired (plan_name, cycle) rows are removed.
 * Gateway ids come from config — an unset id is stored as null (plan unsellable through that gateway).
 */
class SubscriptionPlanSeeder extends Seeder
{
    public static function canonical(): array
    {
        $plans = [
            [
                'plan_name' => 'pro', 'billing_cycle' => 'monthly', 'display_name' => 'Monthly',
                'amount' => PlanCatalog::MONTHLY_AMOUNT_PAISE,
                'amount_usd_cents' => PlanCatalog::MONTHLY_AMOUNT_USD_CENTS,
                'amount_eur_cents' => PlanCatalog::MONTHLY_AMOUNT_EUR_CENTS,
                'creem_product_id_usd' => config('services.creem.product_monthly_usd') ?: null,
                'creem_product_id_eur' => config('services.creem.product_monthly_eur') ?: null,
                'razorpay_plan_id' => config('services.razorpay.plan_monthly') ?: null,
                'total_count' => PlanCatalog::MONTHLY_TOTAL_COUNT,
            ],
            [
                'plan_name' => 'pro', 'billing_cycle' => 'annual', 'display_name' => 'Yearly',
                'amount' => PlanCatalog::ANNUAL_AMOUNT_PAISE,
                'amount_usd_cents' => PlanCatalog::ANNUAL_AMOUNT_USD_CENTS,
                'amount_eur_cents' => PlanCatalog::ANNUAL_AMOUNT_EUR_CENTS,
                'creem_product_id_usd' => config('services.creem.product_annual_usd') ?: null,
                'creem_product_id_eur' => config('services.creem.product_annual_eur') ?: null,
                'razorpay_plan_id' => config('services.razorpay.plan_annual') ?: null,
                'total_count' => PlanCatalog::ANNUAL_TOTAL_COUNT,
            ],
        ];

        return array_map(fn (array $p) => $p + PlanCatalog::CONNECTOR_LIMITS + [
            'entitlements' => PlanCatalog::fullEntitlements(),
            'feature_highlights' => PlanCatalog::featureHighlights(),
            'is_active' => true,
        ], $plans);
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
