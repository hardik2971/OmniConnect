<?php

use Database\Seeders\Growth\SubscriptionPlanSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Plan tiers (starter, pro, enterprise; config/plans.php).
 *  - subscription_plans.amount may be empty: a tier without an INR price isn't sold in INR.
 *  - subscriptions.scheduled_plan_name: a Creem tier switch held until the paid period ends.
 *  - adds the rows of the new tiers, and the new limit/feature keys to existing rows without
 *    changing any stored value (existing Pro subscribers keep their price, gateway ids and limits).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->unsignedInteger('amount')->nullable()->change();
        });
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->string('scheduled_plan_name', 24)->nullable()->after('scheduled_billing_cycle');
        });

        $now = now();
        foreach (SubscriptionPlanSeeder::canonical() as $row) {
            $existing = DB::table('subscription_plans')->where('plan_name', $row['plan_name'])->where('billing_cycle', $row['billing_cycle'])->first();
            if (! $existing) {
                DB::table('subscription_plans')->insert(array_merge($row, [
                    'id' => (string) Str::uuid(),
                    'entitlements' => json_encode($row['entitlements']),
                    'feature_highlights' => json_encode($row['feature_highlights']),
                    'created_at' => $now, 'updated_at' => $now,
                ]));

                continue;
            }
            $stored = json_decode((string) $existing->entitlements, true);
            if (! is_array($stored) || ! isset($stored['limits'], $stored['features'])) {
                continue; // resolved from the catalogue at runtime
            }
            $defaults = $row['entitlements'];
            $merged = [
                'limits' => array_replace($defaults['limits'], (array) $stored['limits']),
                'features' => array_replace($defaults['features'], (array) $stored['features']),
                'channel_types' => $stored['channel_types'] ?? $defaults['channel_types'],
            ];
            DB::table('subscription_plans')->where('id', $existing->id)->update(['entitlements' => json_encode($merged), 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn('scheduled_plan_name');
        });
        // The amount column stays nullable: rows of unpriced tiers may exist.
    }
};
