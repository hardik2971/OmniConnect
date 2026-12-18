<?php

/*
|--------------------------------------------------------------------------
| Plan tiers: the ONE place that says what each plan includes and costs
|--------------------------------------------------------------------------
|
| Three tiers, cheapest first: starter < pro < enterprise. `pro` is the plan every existing
| subscriber and every trial is on: keep its limits and features as they are, or existing customers
| lose things they pay for.
|
| limits   null = unlimited, 0 = none. Monthly limits reset on the 1st of the month.
|          Keys and what they count (EntitlementService::usedFor):
|            contacts_max                 contacts stored
|            seats_included               active team members (owner included)
|            campaigns_per_month          campaigns published in the last 30 days
|            campaign_messages_per_month  campaign recipients sent to this month
|            automation_triggers_per_month automation rule runs this month
|            ai_replies_per_month         AI agent replies (chat + phone) and Comment to DM AI checks this month
|            chatbots_max                 chatbot flows
|            knowledge_bases_max          AI knowledge bases
|            segments_max                 contact segments
|            channels_max                 connected channels besides the WhatsApp number (Telegram, SMS, email…)
|            integrations_max             connected apps (Shopify, HubSpot, Google, Razorpay, Creem, WooCommerce)
|            api_keys_max                 active developer API keys
|            api_calls_per_month          developer API calls this month
|            webhook_endpoints            developer webhook endpoints
|            phone_lines_max              phone numbers for voice bots
|            voice_minutes_per_month      phone call minutes this month
| features true/false. A key left out is false (starter) — see PlanCatalog::FEATURE_KEYS for every key.
| channel_types           channels that can be connected (whatsapp, webchat, telegram, sms, messenger, instagram, email).
| chatbot_nodes_excluded  flow builder steps NOT allowed (every other step is).
| connector               rate limits of the developer API for this tier.
|
| Prices are read from .env in the currency's MAIN unit (499 = ₹499, 9.99 = $9.99), before tax.
| A price left empty means "not on sale": the plans page shows "Contact us" and checkout refuses it.
| A tier is only sold through a gateway when its price AND the gateway's plan/product id are set:
|   India  → Razorpay plan id (RAZORPAY_PLAN_<TIER>_<CYCLE>), INR price
|   others → Creem product id (CREEM_PRODUCT_<TIER>_<CYCLE>_<USD|EUR>), USD/EUR price
| Create the plan/product in the gateway first, with the SAME price, then put its id here.
| Pro keeps today's prices and the old RAZORPAY_PLAN_MONTHLY / CREEM_PRODUCT_MONTHLY_USD… keys when
| its own keys are empty.
|
| After changing ANYTHING here or in .env (prices, gateway ids, limits, features), refresh the config
| cache (php artisan config:cache) and run:
|   php artisan db:seed --class="Database\Seeders\Growth\SubscriptionPlanSeeder"
| The app reads plans from the subscription_plans rows this writes. The plan-tiers migration only adds
| missing rows and missing keys; it never changes a stored price, gateway id or limit.
|
| All limits below for starter and enterprise are PROPOSALS: review them before selling these tiers.
*/

$price = fn (string $key) => env($key) === null || env($key) === '' ? null : (float) env($key);

return [
    // Shown under "Contact us" when a tier has no price (mailto: or a page URL). Empty = text only.
    'contact_url' => env('PLAN_CONTACT_URL'),

    'tiers' => [
        'starter' => [
            'name' => 'Starter',
            'description' => 'For small teams answering customers on WhatsApp and a second channel.',
            'prices' => [
                'monthly' => ['INR' => $price('PLAN_STARTER_MONTHLY_INR'), 'USD' => $price('PLAN_STARTER_MONTHLY_USD'), 'EUR' => $price('PLAN_STARTER_MONTHLY_EUR')],
                'annual' => ['INR' => $price('PLAN_STARTER_ANNUAL_INR'), 'USD' => $price('PLAN_STARTER_ANNUAL_USD'), 'EUR' => $price('PLAN_STARTER_ANNUAL_EUR')],
            ],
            'razorpay' => ['monthly' => env('RAZORPAY_PLAN_STARTER_MONTHLY'), 'annual' => env('RAZORPAY_PLAN_STARTER_ANNUAL')],
            'creem' => [
                'monthly' => ['USD' => env('CREEM_PRODUCT_STARTER_MONTHLY_USD'), 'EUR' => env('CREEM_PRODUCT_STARTER_MONTHLY_EUR')],
                'annual' => ['USD' => env('CREEM_PRODUCT_STARTER_ANNUAL_USD'), 'EUR' => env('CREEM_PRODUCT_STARTER_ANNUAL_EUR')],
            ],
            'limits' => [
                'contacts_max' => 5_000,
                'seats_included' => 3,
                'campaigns_per_month' => 30,
                'campaign_messages_per_month' => 5_000,
                'automation_triggers_per_month' => 1_000,
                'ai_replies_per_month' => 200,
                'chatbots_max' => 5,
                'knowledge_bases_max' => 1,
                'segments_max' => 10,
                'channels_max' => 2,
                'integrations_max' => 2,
                'api_keys_max' => 0,
                'api_calls_per_month' => 0,
                'webhook_endpoints' => 0,
                'phone_lines_max' => 0,
                'voice_minutes_per_month' => 0,
                'additional_user_price' => null,
            ],
            'features' => [
                'catalog' => true,
                'team_inbox_multi_operator' => true,
                'auto_routing' => true,
                'chatbot_builder' => true,
                'knowledge_base' => true,
                'ai_agent' => true,
                'campaign_analytics' => true,
            ],
            'channel_types' => ['whatsapp', 'webchat', 'telegram'],
            'chatbot_nodes_excluded' => ['whatsapp_flow', 'google_sheet', 'webhook', 'collect_payment', 'collect_payment_creem'],
            'connector' => ['tier' => 'starter', 'monthly' => 0],
        ],

        // Today's plan. Every existing subscriber and every trial is here: do not take anything away.
        'pro' => [
            'name' => 'Pro',
            'description' => 'Every channel, AI agents, automation and integrations for growing teams.',
            'prices' => [
                'monthly' => ['INR' => $price('PLAN_PRO_MONTHLY_INR') ?? 1000, 'USD' => $price('PLAN_PRO_MONTHLY_USD') ?? 10.99, 'EUR' => $price('PLAN_PRO_MONTHLY_EUR') ?? 9.99],
                'annual' => ['INR' => $price('PLAN_PRO_ANNUAL_INR') ?? 10000, 'USD' => $price('PLAN_PRO_ANNUAL_USD') ?? 109, 'EUR' => $price('PLAN_PRO_ANNUAL_EUR') ?? 99],
            ],
            // Empty → the older keys (services.razorpay.plan_monthly / services.creem.product_monthly_usd…).
            'razorpay' => ['monthly' => env('RAZORPAY_PLAN_PRO_MONTHLY'), 'annual' => env('RAZORPAY_PLAN_PRO_ANNUAL')],
            'creem' => [
                'monthly' => ['USD' => env('CREEM_PRODUCT_PRO_MONTHLY_USD'), 'EUR' => env('CREEM_PRODUCT_PRO_MONTHLY_EUR')],
                'annual' => ['USD' => env('CREEM_PRODUCT_PRO_ANNUAL_USD'), 'EUR' => env('CREEM_PRODUCT_PRO_ANNUAL_EUR')],
            ],
            'limits' => [
                'automation_triggers_per_month' => 5_000,
                'ai_replies_per_month' => 1_000,
                'api_calls_per_month' => 20_000_000,
                // every other limit: unlimited
            ],
            'features' => 'all',
            'channel_types' => 'all',
            'chatbot_nodes_excluded' => [],
            'connector' => ['tier' => 'enterprise', 'monthly' => 20_000_000],
        ],

        'enterprise' => [
            'name' => 'Enterprise',
            'description' => 'High volume, more AI replies and automation runs, for large teams.',
            'prices' => [
                'monthly' => ['INR' => $price('PLAN_ENTERPRISE_MONTHLY_INR'), 'USD' => $price('PLAN_ENTERPRISE_MONTHLY_USD'), 'EUR' => $price('PLAN_ENTERPRISE_MONTHLY_EUR')],
                'annual' => ['INR' => $price('PLAN_ENTERPRISE_ANNUAL_INR'), 'USD' => $price('PLAN_ENTERPRISE_ANNUAL_USD'), 'EUR' => $price('PLAN_ENTERPRISE_ANNUAL_EUR')],
            ],
            'razorpay' => ['monthly' => env('RAZORPAY_PLAN_ENTERPRISE_MONTHLY'), 'annual' => env('RAZORPAY_PLAN_ENTERPRISE_ANNUAL')],
            'creem' => [
                'monthly' => ['USD' => env('CREEM_PRODUCT_ENTERPRISE_MONTHLY_USD'), 'EUR' => env('CREEM_PRODUCT_ENTERPRISE_MONTHLY_EUR')],
                'annual' => ['USD' => env('CREEM_PRODUCT_ENTERPRISE_ANNUAL_USD'), 'EUR' => env('CREEM_PRODUCT_ENTERPRISE_ANNUAL_EUR')],
            ],
            'limits' => [
                'automation_triggers_per_month' => 25_000,
                'ai_replies_per_month' => 5_000,
                'api_calls_per_month' => 50_000_000,
            ],
            'features' => 'all',
            'channel_types' => 'all',
            'chatbot_nodes_excluded' => [],
            'connector' => ['tier' => 'enterprise', 'monthly' => 50_000_000],
        ],
    ],
];
