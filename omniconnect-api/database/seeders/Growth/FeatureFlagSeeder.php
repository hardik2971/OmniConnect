<?php

namespace Database\Seeders\Growth;

use App\Models\FeatureFlag;
use Illuminate\Database\Seeder;

/**
 * One enabled flag per gate-able surface (port of feature-flag.seeder + constants/feature-flag).
 * Only MISSING keys are inserted — re-seeding must never re-enable a flag an administrator switched off.
 */
class FeatureFlagSeeder extends Seeder
{
    public const DEFAULT_FLAGS = [
        ['key' => 'dashboard', 'name' => 'Dashboard', 'description' => 'Dashboard overview screen.'],
        ['key' => 'inbox', 'name' => 'Team Inbox', 'description' => 'Shared conversation inbox.'],
        ['key' => 'groups', 'name' => 'Groups', 'description' => 'WhatsApp groups management.'],
        ['key' => 'notifications', 'name' => 'Notifications', 'description' => 'In-app notification centre.'],
        ['key' => 'contacts', 'name' => 'Contacts', 'description' => 'Contacts, segments and attributes.'],
        ['key' => 'campaigns', 'name' => 'Campaigns', 'description' => 'Broadcast campaigns and drips.'],
        ['key' => 'templates', 'name' => 'Templates', 'description' => 'WhatsApp message templates.'],
        ['key' => 'automation', 'name' => 'Automation', 'description' => 'Rules, chatbots and sequences.'],
        ['key' => 'commerce', 'name' => 'Commerce', 'description' => 'Product catalog and orders.'],
        ['key' => 'connectors', 'name' => 'Connectors', 'description' => 'Integrations, public API and webhooks.'],
        ['key' => 'analytics', 'name' => 'Analytics', 'description' => 'Inbox and calling analytics.'],
        ['key' => 'billing', 'name' => 'Billing', 'description' => 'Plans, invoices and payment methods.'],
        ['key' => 'settings', 'name' => 'Settings', 'description' => 'Account and channel settings.'],
        ['key' => 'user_management', 'name' => 'User Management', 'description' => 'Users, roles and teams.'],
    ];

    public function run(): void
    {
        $known = FeatureFlag::query()->pluck('key')->all();
        foreach (self::DEFAULT_FLAGS as $flag) {
            if (! in_array($flag['key'], $known, true)) {
                FeatureFlag::query()->create($flag + ['enabled' => true]);
            }
        }
    }
}
