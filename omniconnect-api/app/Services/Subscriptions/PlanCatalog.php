<?php

namespace App\Services\Subscriptions;

/**
 * Plan constants (port of constants/subscription-plan.constants.ts).
 *
 * One plan ("pro"), sold monthly or yearly. Access is binary: a live subscription or a live
 * trial unlocks everything (FULL), anything else unlocks nothing (DENIED). `null` limit = unlimited, `0` = none.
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

    /** Pre-tax list prices. */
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
    ];

    public const LIMIT_KEYS = [
        'campaigns_per_month', 'automation_triggers_per_month', 'seats_included', 'additional_user_price',
        'api_calls_per_month', 'webhook_endpoints', 'ai_replies_per_month', 'chatbots_max', 'contacts_max',
        'segments_max', 'integrations_max',
    ];

    public static function fullEntitlements(): array
    {
        return [
            'limits' => [
                'campaigns_per_month' => null,
                'automation_triggers_per_month' => 5_000,
                'seats_included' => null,
                'additional_user_price' => null,
                'api_calls_per_month' => 20_000_000,
                'webhook_endpoints' => null,
                'ai_replies_per_month' => 1_000,
                'chatbots_max' => null,
                'contacts_max' => null,
                'segments_max' => null,
                'integrations_max' => null,
            ],
            'features' => array_fill_keys(self::FEATURE_KEYS, true),
            'chatbot_node_types' => self::CHATBOT_NODE_TYPES,
        ];
    }

    public static function deniedEntitlements(): array
    {
        $limits = array_fill_keys(self::LIMIT_KEYS, 0);
        $limits['additional_user_price'] = null;

        return [
            'limits' => $limits,
            'features' => array_fill_keys(self::FEATURE_KEYS, false),
            'chatbot_node_types' => [],
        ];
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
