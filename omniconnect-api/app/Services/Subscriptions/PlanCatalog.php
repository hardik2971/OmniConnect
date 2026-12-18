<?php

namespace App\Services\Subscriptions;

/**
 * Plan constants and the plan tiers (starter < pro < enterprise).
 *
 * What each tier includes and costs is defined in config/plans.php (the one place to edit). A live
 * subscription unlocks its tier; a trial (and an unknown plan name) unlocks Pro, today's plan; a lapsed
 * account unlocks nothing (DENIED). `null` limit = unlimited, `0` = none. Prices here are minor units.
 */
final class PlanCatalog
{
    public const PLAN_NAMES = ['starter', 'pro', 'enterprise'];

    public const BILLING_CYCLES = ['monthly', 'annual'];

    public const CURRENCIES = ['USD', 'EUR'];

    /** Real committed subscriptions (CREATED = unpaid checkout intent, never live). */
    public const LIVE_STATUSES = ['active', 'authenticated', 'pending', 'halted', 'paused'];

    /** Statuses that grant access. */
    public const ACCESS_STATUSES = ['active', 'authenticated'];

    public const TERMINAL_STATUSES = ['cancelled', 'expired', 'completed'];

    /** Pre-tax list prices of Pro (defaults of config/plans.php). */
    public const MONTHLY_AMOUNT_PAISE = 100_000;

    public const ANNUAL_AMOUNT_PAISE = 1_000_000;

    public const MONTHLY_AMOUNT_USD_CENTS = 1_099;

    public const ANNUAL_AMOUNT_USD_CENTS = 10_900;

    public const MONTHLY_AMOUNT_EUR_CENTS = 999;

    public const ANNUAL_AMOUNT_EUR_CENTS = 9_900;

    public const MONTHLY_TOTAL_COUNT = 12;

    public const ANNUAL_TOTAL_COUNT = 5;

    public const INDIA_COUNTRY_NAME = 'india';

    public const INDIA_CALLING_CODE = '91';

    public const CONNECTOR_LIMITS = [
        'connector_api_limit_tier' => 'enterprise',
        'connector_monthly_api_call_limit' => 20_000_000,
        'connector_rate_limit_window_seconds' => 10,
        'connector_general_rate_limit' => 100,
        'connector_contacts_rate_limit' => 10,
        'connector_messages_read_rate_limit' => 10,
        'connector_messages_send_rate_limit' => 100,
        'connector_conversations_rate_limit' => 10,
        'connector_templates_rate_limit' => 100,
        'connector_campaigns_rate_limit' => 100,
        'connector_analytics_rate_limit' => 100,
        'connector_media_rate_limit' => 100,
        'connector_operators_rate_limit' => 100,
    ];

    /** Every chatbot node type (reference BotNodeType). */
    public const CHATBOT_NODE_TYPES = [
        'message', 'question', 'condition', 'whatsapp_flow', 'google_sheet', 'subscribe', 'unsubscribe',
        'update_attribute', 'set_tags', 'assign_team', 'assign_user', 'trigger_chatbot', 'update_chat_status',
        'template', 'time_delay', 'webhook', 'catalog', 'product', 'start-ai-agent', 'notify_number',
        'collect_payment', 'collect_payment_creem', 'wait_reply', 'end_session', 'search_product', 'create_deal',
    ];

    public const FEATURE_KEYS = [
        'catalog', 'team_inbox_multi_operator', 'auto_routing', 'chatbot_builder', 'whatsapp_flows',
        'knowledge_base', 'developer_api', 'webhooks', 'ai_agent', 'advanced_analytics', 'scheduled_reports',
        'phone_number_masking', 'ip_whitelisting', 'granular_roles', 'premium_templates', 'conversion_tracking',
        'campaign_analytics', 'dynamic_segments',
        // Added with the plan tiers (all on for Pro and trials, as before).
        'voice', 'call_recordings', 'meta_ads', 'comment_to_dm', 'own_ai_keys', 'multi_channel_campaigns', 'crm_integrations',
    ];

    public const LIMIT_KEYS = [
        'campaigns_per_month', 'automation_triggers_per_month', 'seats_included', 'additional_user_price',
        'api_calls_per_month', 'webhook_endpoints', 'ai_replies_per_month', 'chatbots_max', 'contacts_max',
        'segments_max', 'integrations_max',
        // Added with the plan tiers (unlimited for Pro and trials, as before).
        'campaign_messages_per_month', 'channels_max', 'api_keys_max', 'knowledge_bases_max', 'phone_lines_max',
        'voice_minutes_per_month',
    ];

    /** Cheapest first. */
    public const TIER_ORDER = ['starter', 'pro', 'enterprise'];

    /** The tier of trials, unprovisioned workspaces and unknown plan names (today's plan). */
    public const DEFAULT_TIER = 'pro';

    public const CHANNEL_TYPES = ['whatsapp', 'webchat', 'telegram', 'sms', 'messenger', 'instagram', 'email'];

    /** Limits that count what is kept (not monthly use): a downgrade below them is refused. */
    public const STANDING_LIMITS = [
        'contacts_max', 'seats_included', 'chatbots_max', 'knowledge_bases_max', 'segments_max', 'channels_max',
        'integrations_max', 'api_keys_max', 'webhook_endpoints', 'phone_lines_max',
    ];

    public const LIMIT_LABELS = [
        'contacts_max' => 'Contacts',
        'seats_included' => 'Team members',
        'campaigns_per_month' => 'Campaigns per 30 days',
        'campaign_messages_per_month' => 'Campaign messages a month',
        'automation_triggers_per_month' => 'Automation runs a month',
        'ai_replies_per_month' => 'AI replies a month',
        'chatbots_max' => 'Chatbot flows',
        'knowledge_bases_max' => 'Knowledge bases',
        'segments_max' => 'Segments',
        'channels_max' => 'Extra channels',
        'integrations_max' => 'Connected apps',
        'api_keys_max' => 'API keys',
        'api_calls_per_month' => 'API calls a month',
        'webhook_endpoints' => 'Webhook endpoints',
        'phone_lines_max' => 'Phone numbers',
        'voice_minutes_per_month' => 'Call minutes a month',
    ];

    public const FEATURE_LABELS = [
        'catalog' => 'WhatsApp catalog',
        'team_inbox_multi_operator' => 'Shared team inbox',
        'auto_routing' => 'Auto routing',
        'chatbot_builder' => 'Chatbot builder',
        'whatsapp_flows' => 'WhatsApp Flows',
        'knowledge_base' => 'Knowledge base',
        'developer_api' => 'Developer API',
        'webhooks' => 'Developer webhooks',
        'ai_agent' => 'AI agent',
        'advanced_analytics' => 'Analytics exports',
        'scheduled_reports' => 'Scheduled reports',
        'phone_number_masking' => 'Phone number masking',
        'ip_whitelisting' => 'API IP allow list',
        'granular_roles' => 'Custom roles',
        'premium_templates' => 'Carousel and offer templates',
        'conversion_tracking' => 'Conversion tracking',
        'campaign_analytics' => 'Campaign analytics',
        'dynamic_segments' => 'Dynamic segments',
        'voice' => 'Phone calls and voice bots',
        'call_recordings' => 'Call recordings',
        'meta_ads' => 'Meta ads',
        'comment_to_dm' => 'Comment to DM',
        'own_ai_keys' => 'Your own AI keys',
        'multi_channel_campaigns' => 'Campaigns on other channels, with fallback',
        'crm_integrations' => 'HubSpot, Salesforce and Zoho',
    ];

    public const CHANNEL_LABELS = [
        'whatsapp' => 'WhatsApp', 'webchat' => 'Website chat', 'telegram' => 'Telegram', 'sms' => 'SMS',
        'messenger' => 'Messenger', 'instagram' => 'Instagram', 'email' => 'Email',
    ];

    /** Trials and Pro (today's plan): everything on. */
    public static function fullEntitlements(): array
    {
        return self::tierEntitlements(self::DEFAULT_TIER);
    }

    public static function deniedEntitlements(): array
    {
        $limits = array_fill_keys(self::LIMIT_KEYS, 0);
        $limits['additional_user_price'] = null;

        return [
            'limits' => $limits,
            'features' => array_fill_keys(self::FEATURE_KEYS, false),
            'channel_types' => [],
            'chatbot_node_types' => [],
        ];
    }

    // ── Tiers (config/plans.php) ─────────────────────────────────────────────

    /** @return array<string, array> tier name → its config, cheapest first */
    public static function tiers(): array
    {
        $config = (array) config('plans.tiers', []);
        $out = [];
        foreach (self::TIER_ORDER as $name) {
            if (isset($config[$name]) && is_array($config[$name])) {
                $out[$name] = $config[$name];
            }
        }

        return $out;
    }

    public static function isTier(?string $name): bool
    {
        return $name !== null && array_key_exists($name, self::tiers());
    }

    /** 1 = cheapest; 0 = unknown. */
    public static function rank(?string $name): int
    {
        $i = array_search($name, self::TIER_ORDER, true);

        return $i === false ? 0 : $i + 1;
    }

    public static function tierName(?string $name): string
    {
        return (string) (self::tiers()[$name]['name'] ?? ucfirst((string) $name));
    }

    /** Full entitlements of a tier (every limit and feature key present). Unknown names get Pro's. */
    public static function tierEntitlements(string $name): array
    {
        $tiers = self::tiers();
        $tier = $tiers[$name] ?? $tiers[self::DEFAULT_TIER] ?? [];

        $limits = array_fill_keys(self::LIMIT_KEYS, null);
        foreach ((array) ($tier['limits'] ?? []) as $key => $value) {
            $limits[$key] = $value === null ? null : (int) $value;
        }

        $features = ($tier['features'] ?? 'all') === 'all'
            ? array_fill_keys(self::FEATURE_KEYS, true)
            : array_replace(array_fill_keys(self::FEATURE_KEYS, false), array_map('boolval', (array) $tier['features']));

        $channels = ($tier['channel_types'] ?? 'all') === 'all' ? self::CHANNEL_TYPES : array_values((array) $tier['channel_types']);
        if (! in_array('whatsapp', $channels, true)) {
            array_unshift($channels, 'whatsapp');
        }

        return [
            'limits' => $limits,
            'features' => $features,
            'channel_types' => $channels,
            'chatbot_node_types' => array_values(array_diff(self::CHATBOT_NODE_TYPES, (array) ($tier['chatbot_nodes_excluded'] ?? []))),
        ];
    }

    /** Developer API limits stored on a tier's plan rows. */
    public static function connectorLimits(string $name): array
    {
        $c = (array) (self::tiers()[$name]['connector'] ?? []);

        return array_replace(self::CONNECTOR_LIMITS, [
            'connector_api_limit_tier' => $c['tier'] ?? self::CONNECTOR_LIMITS['connector_api_limit_tier'],
            'connector_monthly_api_call_limit' => (int) ($c['monthly'] ?? self::CONNECTOR_LIMITS['connector_monthly_api_call_limit']),
        ]);
    }

    /** Price in minor units (paise / cents), or null when not set (= not on sale). Never 0. */
    public static function price(string $tier, string $cycle, string $currency): ?int
    {
        $value = self::tiers()[$tier]['prices'][$cycle][strtoupper($currency)] ?? null;
        if (! is_numeric($value) || (float) $value <= 0) {
            return null;
        }

        return (int) round((float) $value * 100);
    }

    /** Razorpay plan id or Creem product id of a tier, or null. Pro falls back to the older single-plan keys. */
    public static function gatewayId(string $tier, string $cycle, string $provider, string $currency = 'INR'): ?string
    {
        $config = self::tiers()[$tier] ?? [];
        $id = $provider === 'razorpay'
            ? ($config['razorpay'][$cycle] ?? null)
            : ($config['creem'][$cycle][strtoupper($currency)] ?? null);
        if ((! is_string($id) || trim($id) === '') && $tier === self::DEFAULT_TIER) {
            $id = $provider === 'razorpay'
                ? config('services.razorpay.plan_'.$cycle)
                : config('services.creem.product_'.$cycle.'_'.strtolower($currency));
        }

        return is_string($id) && trim($id) !== '' ? trim($id) : null;
    }

    /** Can this tier be bought in this cycle and currency (price AND gateway id set)? */
    public static function purchasable(string $tier, string $cycle, string $currency): bool
    {
        $currency = strtoupper($currency);
        $provider = $currency === 'INR' ? 'razorpay' : 'creem';

        return self::isTier($tier) && self::price($tier, $cycle, $currency) !== null
            && self::gatewayId($tier, $cycle, $provider, $currency) !== null;
    }

    /** The cheapest tier that includes a feature (also `channel:<type>` and `chatbot_node:<type>`). */
    public static function lowestTierWith(string $feature): ?string
    {
        foreach (array_keys(self::tiers()) as $name) {
            $e = self::tierEntitlements($name);
            $has = match (true) {
                str_starts_with($feature, 'channel:') => in_array(substr($feature, 8), $e['channel_types'], true),
                str_starts_with($feature, 'chatbot_node:') => in_array(substr($feature, 13), $e['chatbot_node_types'], true),
                default => (bool) ($e['features'][$feature] ?? false),
            };
            if ($has) {
                return $name;
            }
        }

        return null;
    }

    /** The cheapest tier whose limit allows `$needed` units (only tiers ranked above `$above`, when given). */
    public static function lowestTierAllowing(string $limitKey, int $needed, ?string $above = null): ?string
    {
        foreach (array_keys(self::tiers()) as $name) {
            if ($above !== null && self::rank($name) <= self::rank($above)) {
                continue;
            }
            $limit = self::tierEntitlements($name)['limits'][$limitKey] ?? null;
            if ($limit === null || $needed <= $limit) {
                return $name;
            }
        }

        return null;
    }

    public static function label(string $key): string
    {
        if (str_starts_with($key, 'channel:')) {
            return self::CHANNEL_LABELS[substr($key, 8)] ?? ucfirst(substr($key, 8));
        }

        return self::LIMIT_LABELS[$key] ?? self::FEATURE_LABELS[$key] ?? ucfirst(str_replace('_', ' ', $key));
    }

    /** The bullet list on a tier's card, derived from its limits and features. */
    public static function tierHighlights(string $name): array
    {
        $e = self::tierEntitlements($name);
        $out = [];
        foreach (['contacts_max', 'seats_included', 'campaign_messages_per_month', 'ai_replies_per_month', 'automation_triggers_per_month', 'chatbots_max'] as $key) {
            $v = $e['limits'][$key];
            $out[] = ['label' => self::LIMIT_LABELS[$key].': '.($v === null ? 'unlimited' : number_format($v)), 'description' => null];
        }
        $out[] = ['label' => 'Channels: '.implode(', ', array_map(fn ($c) => self::CHANNEL_LABELS[$c] ?? $c, $e['channel_types'])), 'description' => null];
        foreach (['developer_api', 'voice', 'comment_to_dm', 'meta_ads', 'own_ai_keys', 'multi_channel_campaigns', 'crm_integrations'] as $key) {
            if ($e['features'][$key]) {
                $out[] = ['label' => self::FEATURE_LABELS[$key], 'description' => null];
            }
        }

        return $out;
    }

    public static function featureHighlights(): array
    {
        return [
            ['label' => 'Official WhatsApp API', 'description' => 'Send & receive on the WhatsApp Business Cloud API'],
            ['label' => 'Multi-agent team inbox', 'description' => 'Shared inbox with teams, auto-routing, tags, notes & operator reports'],
            ['label' => 'Broadcast campaigns', 'description' => 'Multimedia campaigns with open & read tracking'],
            ['label' => 'Lead capture', 'description' => 'Capture & organize leads from WhatsApp chats'],
            ['label' => 'Chatbot & flow builder', 'description' => 'Visual builder, WhatsApp Flows & knowledge base'],
            ['label' => 'Automation', 'description' => 'Keyword auto-replies, sequences & drips'],
            ['label' => 'WhatsApp Catalog', 'description' => 'Showcase your product catalog on WhatsApp'],
            ['label' => 'Advanced analytics', 'description' => 'Inbox & call analytics + scheduled reports'],
            ['label' => 'Security & compliance', 'description' => 'Phone-number masking & granular roles'],
            ['label' => 'Extensive webhooks & API', 'description' => 'Unlimited endpoints + 20M API calls/mo'],
            ['label' => 'Boost conversion', 'description' => 'Carousel & limited-time-offer templates; click tracking'],
            ['label' => 'More integrations', 'description' => 'HubSpot, Shopify, Google Sheets, Razorpay & Creem'],
            ['label' => 'AI agent replies', 'description' => '1,000 AI replies/mo'],
            ['label' => 'Priority support + CSM', 'description' => 'Priority email & chat with a dedicated CSM'],
        ];
    }

    /** `billing_details.country` is free text: India is matched by name. */
    public static function isIndia(?string $country): bool
    {
        return strtolower(trim((string) $country)) === self::INDIA_COUNTRY_NAME;
    }
}
