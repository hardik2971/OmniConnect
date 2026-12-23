<?php

return [
    'postmark' => ['key' => env('POSTMARK_API_KEY')],
    'resend' => ['key' => env('RESEND_API_KEY')],
    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'frontend_url' => env('FRONTEND_URL', 'http://localhost:3001'),
    'website_url' => env('WEBSITE_URL', 'http://localhost:3000'),

    'meta' => [
        'graph_version' => env('META_GRAPH_VERSION', 'v23.0'),
        // Meta ends its ads versions after about a year, long before the others.
        'ads_version' => env('META_ADS_VERSION') ?: 'v27.0',
        'graph_url' => 'https://graph.facebook.com',
        'app_id' => env('META_APP_ID'),
        'app_secret' => env('META_APP_SECRET'),
        'config_id' => env('META_CONFIG_ID'),
        'webhook_verify_token' => env('WHATSAPP_WEBHOOK_VERIFY_TOKEN'),
        // Flow JSON schema version stamped on WhatsApp Flows built in-app.
        'flow_json_version' => (env('META_FLOW_JSON_VERSION') ?: '7.3'),
    ],

    // Sign-up e-mail verification code: true|false; empty = on only when a real mailer is configured.
    'auth' => ['signup_email_otp' => env('SIGNUP_EMAIL_OTP')],

    // AI provider for every AI feature: anthropic | openai (empty = whichever key is set, Anthropic first).
    'ai' => ['provider' => env('AI_PROVIDER')],

    'openai' => [
        'key' => env('OPENAI_API_KEY'),
        'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
        'base_url' => env('OPENAI_BASE_URL'), // empty = OpenAI; set for any OpenAI-compatible provider
        // Written-out calls always use OpenAI. Only needed when OPENAI_API_KEY belongs to another provider.
        'transcription_key' => env('OPENAI_TRANSCRIPTION_KEY'),
        'transcription_model' => env('OPENAI_TRANSCRIPTION_MODEL', 'whisper-1'),
    ],

    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'model' => env('ANTHROPIC_MODEL', 'claude-sonnet-5-5'),
    ],

    'razorpay' => [
        'key_id' => env('RAZORPAY_KEY_ID'),
        'key_secret' => env('RAZORPAY_KEY_SECRET'),
        'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
        // Platform subscription plans (OmniConnect's own Razorpay account)
        'plan_monthly' => env('RAZORPAY_PLAN_MONTHLY'),
        'plan_annual' => env('RAZORPAY_PLAN_ANNUAL'),
    ],
    'creem' => [
        'api_key' => env('CREEM_API_KEY'),
        'webhook_secret' => env('CREEM_WEBHOOK_SECRET'),
        // Platform subscription products (OmniConnect's own Creem account; merchants connect their own keys per business)
        'product_monthly_usd' => env('CREEM_PRODUCT_MONTHLY_USD'),
        'product_annual_usd' => env('CREEM_PRODUCT_ANNUAL_USD'),
        'product_monthly_eur' => env('CREEM_PRODUCT_MONTHLY_EUR'),
        'product_annual_eur' => env('CREEM_PRODUCT_ANNUAL_EUR'),
    ],
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect_uri' => env('GOOGLE_SHEETS_REDIRECT_URI'), // default: {APP_URL}/api/v1/connectors/google/callback
    ],
    'hubspot' => [
        'client_id' => env('HUBSPOT_CLIENT_ID'),
        'client_secret' => env('HUBSPOT_CLIENT_SECRET'),
        'redirect_uri' => env('HUBSPOT_REDIRECT_URI'),
        'webhook_url' => env('HUBSPOT_WEBHOOK_URL'),
        'workflow_action_url' => env('HUBSPOT_WORKFLOW_ACTION_URL'),
        'timeline_event_type' => env('HUBSPOT_TIMELINE_EVENT_TYPE'),
    ],
    'salesforce' => [
        'client_id' => env('SALESFORCE_CLIENT_ID'),
        'client_secret' => env('SALESFORCE_CLIENT_SECRET'),
        'login_url' => (env('SALESFORCE_LOGIN_URL') ?: 'https://login.salesforce.com'),
    ],
    'zoho' => [
        'client_id' => env('ZOHO_CLIENT_ID'),
        'client_secret' => env('ZOHO_CLIENT_SECRET'),
        'accounts_url' => (env('ZOHO_ACCOUNTS_URL') ?: 'https://accounts.zoho.com'),
    ],
    // Public demo only: refresh the sample data of this owner's workspace every night (omniconnect:demo-data --reset).
    'demo' => [
        'reset_email' => env('DEMO_RESET_EMAIL') ?: null,
    ],

    'shopify' => [
        'api_key' => env('SHOPIFY_API_KEY'),
        'api_secret' => env('SHOPIFY_API_SECRET'),
        'api_version' => (env('SHOPIFY_API_VERSION') ?: '2025-07'),
        'scopes' => env('SHOPIFY_SCOPES'),
        'redirect_uri' => env('SHOPIFY_REDIRECT_URI'),
        'webhook_url' => env('SHOPIFY_WEBHOOK_URL'),
        'app_store_url' => env('SHOPIFY_APP_STORE_URL'),
        'default_country' => (env('SHOPIFY_DEFAULT_COUNTRY') ?: 'IN'),
    ],
    // ── Inbox & messaging (core) ──
    'default_phone_region_code' => env('DEFAULT_PHONE_REGION_CODE', '91'),
    'vapid' => [
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'subject' => env('VAPID_SUBJECT', 'mailto:support@example.com'),
        'action_secret' => env('PUSH_ACTION_SECRET'),
    ],
    'apple' => ['client_id' => env('APPLE_CLIENT_ID')], // Services ID (comma-separate several audiences)
    'facebook' => ['app_id' => env('FACEBOOK_APP_ID'), 'app_secret' => env('FACEBOOK_APP_SECRET')], // falls back to META_APP_ID/SECRET

    // ── Growth, automation, commerce & platform ──
    'campaigns' => ['chunk_size' => (int) (env('CAMPAIGN_CHUNK_SIZE') ?: 70)],
    'automation' => ['customer_unresponsive_delay_seconds' => (int) (env('CUSTOMER_UNRESPONSIVE_DELAY_SECONDS') ?: 600)],
    'nvidia' => [ // AI image generation provider (Anthropic has none); /ai/generate-image returns 501 when unset
        'api_key' => env('NVIDIA_API_KEY'),
        'image_api_base' => (env('NVIDIA_IMAGE_API_BASE') ?: 'https://ai.api.nvidia.com/v1/genai'),
        'image_model' => (env('NVIDIA_IMAGE_MODEL') ?: 'black-forest-labs/flux.1-schnell'),
    ],
    'connector_api' => [
        'default_country_code' => (env('CONNECTOR_API_DEFAULT_COUNTRY_CODE') ?: '91'),
        'defaults' => [],
    ],
    'company' => [ // invoice issuer details (GST)
        'legal_name' => env('COMPANY_LEGAL_NAME'),
        'address_line1' => env('COMPANY_ADDRESS_LINE1'),
        'address_line2' => env('COMPANY_ADDRESS_LINE2'),
        'city' => env('COMPANY_CITY'),
        'state' => env('COMPANY_STATE'),
        'zip' => env('COMPANY_ZIP'),
        'country' => (env('COMPANY_COUNTRY') ?: 'India'),
        'gstin' => env('COMPANY_GSTIN'),
        'email' => env('COMPANY_EMAIL'),
        'phone' => env('COMPANY_PHONE'),
        'website' => env('COMPANY_WEBSITE'),
        'gst_rate' => (env('GST_RATE') ?: 18),
        'gst_sac_code' => (env('GST_SAC_CODE') ?: '9973'),
        'gst_inclusive' => (env('GST_INCLUSIVE') === '' ? true : env('GST_INCLUSIVE', true)),
    ],
    'webpush' => [ // landing-page notifications reuse the core VAPID keys
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'subject' => env('VAPID_SUBJECT', 'mailto:support@example.com'),
    ],
    'landing' => ['push_admin_secret' => env('LANDING_PUSH_ADMIN_SECRET')],
    'support' => ['email' => env('SUPPORT_EMAIL'), 'desk_secret' => env('SUPPORT_DESK_SECRET'), 'url' => env('SUPPORT_URL'), 'whatsapp' => env('SUPPORT_WHATSAPP'),
        'agents' => array_values(array_filter(array_map(fn ($e) => strtolower(trim($e)), explode(',', (string) env('SUPPORT_AGENTS')))))],

    // Android push (FCM HTTP v1). `credentials` = service-account JSON file path or raw JSON; the
    // individual fields override it. Delivery is skipped (debug log) when unconfigured.
    'fcm' => [
        'credentials' => env('FCM_CREDENTIALS'),
        'project_id' => env('FCM_PROJECT_ID'),
        'client_email' => env('FCM_CLIENT_EMAIL'),
        'private_key' => env('FCM_PRIVATE_KEY'),
    ],

    // iOS push (APNs token auth). `private_key` = .p8 PEM (\n-escaped allowed) or a file path.
    'apns' => [
        'key_id' => env('APNS_KEY_ID'),
        'team_id' => env('APNS_TEAM_ID'),
        'private_key' => env('APNS_PRIVATE_KEY'),
        'bundle_id' => env('APNS_BUNDLE_ID'),
        'production' => (bool) env('APNS_PRODUCTION', false),
    ],

    // Email channel (SMTP + IMAP per workspace). Mail servers on private/local addresses are refused unless this is on (local testing only).
    'email_channel' => [
        'allow_private_hosts' => (bool) env('EMAIL_CHANNEL_ALLOW_PRIVATE_HOSTS', false),
    ],
];
