<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Reference data for the growth/automation/commerce half: subscription plans, feature flags,
 * chatbot templates and built-in automation rules. Every child seeder is idempotent.
 */
class GrowthSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            Growth\SubscriptionPlanSeeder::class,
            Growth\FeatureFlagSeeder::class,
            Growth\ChatbotTemplateSeeder::class,
            Growth\BuiltInRuleSeeder::class,
        ] as $seeder) {
            if (class_exists($seeder)) {
                $this->call($seeder);
            }
        }
    }
}
