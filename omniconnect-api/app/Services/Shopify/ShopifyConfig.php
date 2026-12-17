<?php

namespace App\Services\Shopify;

/**
 * Shopify integration constants + config accessors (port of config/shopify.ts and
 * constants/shopify.constants.ts). Config keys live under services.shopify.*.
 */
class ShopifyConfig
{
    /** OAuth scopes (comma-separated in the authorize URL). */
    public const SCOPES = [
        'read_orders',
        'read_fulfillments',
        'read_checkouts',
        'read_customers',
        'write_orders',
        'read_merchant_managed_fulfillment_orders',
        'read_third_party_fulfillment_orders',
        'read_products',
        // Mark orders as fulfilled from our orders view (fulfillmentCreate).
        'write_merchant_managed_fulfillment_orders',
        // Copy discount codes into the store (discountCodeBasicCreate).
        'write_discounts',
    ];

    /** Scopes a feature needs (any one of them is enough). Stores connected earlier may lack them. */
    public const FEATURE_SCOPES = [
        'import_orders' => ['read_orders', 'write_orders'],
        'fulfil_orders' => ['write_merchant_managed_fulfillment_orders', 'write_assigned_fulfillment_orders'],
        'discounts' => ['write_discounts'],
    ];

    /** Whether a granted scope string (comma separated) allows a feature from FEATURE_SCOPES. */
    public static function allows(?string $granted, string $feature): bool
    {
        $have = array_filter(array_map('trim', explode(',', (string) $granted)));

        return (bool) array_intersect(self::FEATURE_SCOPES[$feature] ?? [], $have);
    }

    public const STATE_PURPOSE = 'shopify';

    public const CLAIM_PURPOSE = 'shopify_claim';

    public const STATE_TTL_SECONDS = 600;        // 10 minutes

    public const CLAIM_TTL_SECONDS = 1800;       // 30 minutes

    /** Webhook topics registered on connect (GraphQL webhookSubscriptionCreate). */
    public const WEBHOOK_TOPICS = [
        'ORDERS_CREATE',
        'ORDERS_UPDATED',
        'ORDERS_PAID',
        'ORDERS_FULFILLED',
        'FULFILLMENTS_CREATE',
        'FULFILLMENTS_UPDATE',
        'FULFILLMENT_ORDERS_PLACED_ON_HOLD',
        'CHECKOUTS_CREATE',
        'CHECKOUTS_UPDATE',
        'APP_UNINSTALLED',
        'APP_SUBSCRIPTIONS_UPDATE',
    ];

    public const COD_PAYLOAD_RE = '/^cod_(confirm|cancel):(.+)$/';

    public const COD_GATEWAY_RE = '/cash on delivery|\bcod\b/i';

    public const CATALOG_RETAILER_ID_RE = '/^shopify_[a-z]{2}_(\d+)_(\d+)$/i';

    // ─── Settings ────────────────────────────────────────────────────────────
    public const SETTINGS_DEFAULTS = [
        'order_confirmation_enabled' => true,
        'shipment_enabled' => true,
        'cod_enabled' => true,
        'abandoned_cart_enabled' => false,
        'order_in_progress_enabled' => false,
        'order_on_hold_enabled' => false,
        'order_delivered_enabled' => false,
        'payment_pending_enabled' => false,
        'payment_received_enabled' => false,
        'abandoned_cart_delay_minutes' => 60,
    ];

    public const MIN_ABANDONED_CART_DELAY_MINUTES = 5;

    public const MAX_ABANDONED_CART_DELAY_MINUTES = 1440;

    // ─── Retention ───────────────────────────────────────────────────────────
    public const RETENTION_DAYS = 365;

    public const RETENTION_BATCH_LIMIT = 1000;

    public const RETENTION_MAX_BATCHES = 50;

    public const PENDING_CONNECTION_TTL_HOURS = 24;

    public const TOKEN_REFRESH_MARGIN_SECONDS = 300;

    public const REFRESH_TOKEN_RENEW_WITHIN_DAYS = 14;

    // ─── Add-on billing ──────────────────────────────────────────────────────
    public const ADDON_NAME = 'Shopify automations';

    public const ADDON_PRICE = '4.99';

    public const ADDON_CURRENCY = 'USD';

    public const AUTOMATIONS_LOCKED_MESSAGE = 'Upgrade for $4.99 to access Shopify automated messaging.';

    /** Shopify AppSubscriptionStatus → our add-on status (PENDING/ACCEPTED leave the row as is). */
    public const ADDON_STATUS_FROM_SHOPIFY = [
        'ACTIVE' => 'active',
        'FROZEN' => 'frozen',
        'CANCELLED' => 'cancelled',
        'DECLINED' => 'declined',
        'EXPIRED' => 'expired',
    ];

    public const ADDON_TERMINAL_STATUSES = ['cancelled', 'declined', 'expired'];

    public const ADDON_BILLED_STATUSES = ['active', 'frozen'];

    /** Statuses of a plan subscription (E1's `subscriptions`) that still bill through a store. */
    public const LIVE_PLAN_STATUSES = ['active', 'authenticated', 'pending', 'halted', 'paused'];

    public const APP_SUBSCRIPTION_CREATE = <<<'GQL'
      mutation appSubscriptionCreate($name: String!, $returnUrl: URL!, $test: Boolean, $trialDays: Int, $lineItems: [AppSubscriptionLineItemInput!]!) {
        appSubscriptionCreate(name: $name, returnUrl: $returnUrl, test: $test, trialDays: $trialDays, lineItems: $lineItems, replacementBehavior: APPLY_IMMEDIATELY) {
          appSubscription { id }
          confirmationUrl
          userErrors { field message }
        }
      }
    GQL;

    public const APP_SUBSCRIPTION_QUERY = <<<'GQL'
      query appSubscription($id: ID!) {
        node(id: $id) { ... on AppSubscription { id status currentPeriodEnd trialDays createdAt } }
      }
    GQL;

    public const APP_SUBSCRIPTION_CANCEL = <<<'GQL'
      mutation appSubscriptionCancel($id: ID!) {
        appSubscriptionCancel(id: $id, prorate: true) {
          appSubscription { id status }
          userErrors { field message }
        }
      }
    GQL;

    public const DEV_STORE_QUERY = '{ shop { plan { partnerDevelopment } } }';

    // ─── Compliance ──────────────────────────────────────────────────────────
    public const REDACTED_CONTACT_NAME = 'Redacted customer';

    public const REDACTED_CONTACT_NO_PREFIX = 'redacted-';

    public const CONTACT_LOOKUP_BATCH = 500;

    // ─── Templates ───────────────────────────────────────────────────────────
    /** Built-in template names (must match the templates created in Meta). */
    public const TEMPLATES = [
        'orderConfirmation' => 'shopify_order_confirmation',
        'orderShipped' => 'shopify_order_fulfilled',
        'orderFulfilled' => 'shopify_order_shipped',
        'codConfirmation' => 'shopify_cod_confirmation',
        'abandonedCart' => 'shopify_abandoned_cart',
        'orderOnHold' => 'shopify_order_on_hold',
        'orderDelivered' => 'shopify_order_delivered',
        'paymentPending' => 'shopify_payment_pending',
        'paymentReceived' => 'shopify_payment_received',
    ];

    /** Variables a merchant can map onto a custom template's placeholders. */
    public const AUTOMATION_VARIABLES = [
        'customer_name' => 'Customer name',
        'order_number' => 'Order number',
        'order_total' => 'Order total',
        'currency' => 'Currency',
        'tracking_number' => 'Tracking number',
        'tracking_url' => 'Tracking URL',
        'order_status_url' => 'Order status URL',
        'payment_url' => 'Payment link',
        'recovery_url' => 'Cart recovery link',
    ];

    /** Canonical definitions of the templates created in the merchant's WhatsApp account. */
    public static function templateDefinitions(): array
    {
        $t = self::TEMPLATES;

        return [
            [
                'key' => 'orderConfirmation', 'name' => $t['orderConfirmation'], 'label' => 'Order confirmation',
                'category' => 'UTILITY', 'language' => 'en_US',
                'components' => [[
                    'type' => 'BODY',
                    'text' => "Hi {{1}}, thanks for your order! 🎉\n\nWe have got it and our team is preparing it for dispatch.\n\nOrder number: {{2}}\nOrder total: {{3}}\n\nWe will message you here the moment it ships. Thanks for shopping with us!",
                    'example' => ['body_text' => [['Dhruvik', '#1001', 'INR 785.95']]],
                ]],
            ],
            [
                'key' => 'orderShipped', 'name' => $t['orderShipped'], 'label' => 'Shipment update',
                'category' => 'UTILITY', 'language' => 'en_US',
                'components' => [[
                    'type' => 'BODY',
                    'text' => "Good news, your order is on its way! 🚚\n\nOrder number: {{1}}\nTracking number: {{2}}\nTrack your package here: {{3}}\n\nWe hope you love your purchase. Thanks for shopping with us!",
                    'example' => ['body_text' => [['#1001', 'CP123456789', 'https://track.example.com/CP123456789']]],
                ]],
            ],
            [
                'key' => 'codConfirmation', 'name' => $t['codConfirmation'], 'label' => 'COD confirmation',
                'category' => 'UTILITY', 'language' => 'en_US',
                'components' => [
                    [
                        'type' => 'BODY',
                        'text' => "Hi {{1}}, please confirm your Cash on Delivery order so we can ship it.\n\nOrder number: {{2}}\nAmount to pay on delivery: {{3}}\n\nTap a button below to confirm or cancel this order.",
                        'example' => ['body_text' => [['Dhruvik', '#1001', 'INR 785.95']]],
                    ],
                    ['type' => 'BUTTONS', 'buttons' => [
                        ['type' => 'QUICK_REPLY', 'text' => 'Confirm order'],
                        ['type' => 'QUICK_REPLY', 'text' => 'Cancel order'],
                    ]],
                ],
            ],
            [
                'key' => 'abandonedCart', 'name' => $t['abandonedCart'], 'label' => 'Abandoned cart',
                'category' => 'MARKETING', 'language' => 'en_US',
                'components' => [
                    [
                        'type' => 'BODY',
                        'text' => "Hi {{1}}, you left some items in your cart 🛒\n\nYour picks are still saved. Complete your purchase here:\n{{2}}\n\nHurry, they may sell out soon!",
                        'example' => ['body_text' => [['Dhruvik', 'https://shop.example.com/cart/abc123']]],
                    ],
                    ['type' => 'FOOTER', 'text' => 'Reply STOP to unsubscribe'],
                ],
            ],
            [
                'key' => 'orderOnHold', 'name' => $t['orderOnHold'], 'label' => 'Order on hold',
                'category' => 'UTILITY', 'language' => 'en_US',
                'components' => [[
                    'type' => 'BODY',
                    'text' => "Hi {{1}}, your order {{2}} is currently on hold. ⏸️\n\nOur team is looking into it and will update you shortly. Thanks for your patience!",
                    'example' => ['body_text' => [['Dhruvik', '#1001']]],
                ]],
            ],
            [
                'key' => 'paymentPending', 'name' => $t['paymentPending'], 'label' => 'Payment pending',
                'category' => 'UTILITY', 'language' => 'en_US',
                'components' => [[
                    'type' => 'BODY',
                    'text' => "Hi {{1}}, your order {{2}} is reserved but still awaiting payment.\n\nAmount due: {{3}}\nComplete your payment here: {{4}}\n\nWe will start processing it as soon as the payment is received.",
                    'example' => ['body_text' => [['Dhruvik', '#1001', 'INR 785.95', 'https://shop.example.com/orders/abc123']]],
                ]],
            ],
            [
                'key' => 'paymentReceived', 'name' => $t['paymentReceived'], 'label' => 'Payment received',
                'category' => 'UTILITY', 'language' => 'en_US',
                'components' => [[
                    'type' => 'BODY',
                    'text' => "Hi {{1}}, we have received your payment for order {{2}}. ✅\n\nAmount paid: {{3}}\n\nThank you! We are now preparing your order for dispatch.",
                    'example' => ['body_text' => [['Dhruvik', '#1001', 'INR 785.95']]],
                ]],
            ],
            [
                'key' => 'orderDelivered', 'name' => $t['orderDelivered'], 'label' => 'Order delivered',
                'category' => 'UTILITY', 'language' => 'en_US',
                'components' => [[
                    'type' => 'BODY',
                    'text' => "Hi {{1}}, your order {{2}} has been delivered! 🎉\n\nWe hope you love it. If anything is not right, just reply here and we will help.\n\nThanks for shopping with us!",
                    'example' => ['body_text' => [['Dhruvik', '#1001']]],
                ]],
            ],
        ];
    }

    /** The automation event catalog (order = setup UI order). */
    public static function automationEvents(): array
    {
        return [
            ['key' => 'order_confirmation', 'template_key' => 'orderConfirmation', 'setting_key' => 'order_confirmation_enabled', 'sent_at_key' => 'confirmation_sent_at',
                'default_vars' => ['customer_name', 'order_number', 'order_total'],
                'available_vars' => ['customer_name', 'order_number', 'order_total', 'currency', 'order_status_url'], 'needs_reconnect' => false, 'uses_buttons' => false],
            ['key' => 'payment_pending', 'template_key' => 'paymentPending', 'setting_key' => 'payment_pending_enabled', 'sent_at_key' => 'payment_pending_sent_at',
                'default_vars' => ['customer_name', 'order_number', 'order_total', 'payment_url'],
                'available_vars' => ['customer_name', 'order_number', 'order_total', 'currency', 'payment_url', 'order_status_url'], 'needs_reconnect' => false, 'uses_buttons' => false],
            ['key' => 'payment_received', 'template_key' => 'paymentReceived', 'setting_key' => 'payment_received_enabled', 'sent_at_key' => 'payment_received_sent_at',
                'default_vars' => ['customer_name', 'order_number', 'order_total'],
                'available_vars' => ['customer_name', 'order_number', 'order_total', 'currency', 'order_status_url'], 'needs_reconnect' => true, 'uses_buttons' => false],
            ['key' => 'order_on_hold', 'template_key' => 'orderOnHold', 'setting_key' => 'order_on_hold_enabled', 'sent_at_key' => 'on_hold_sent_at',
                'default_vars' => ['customer_name', 'order_number'],
                'available_vars' => ['customer_name', 'order_number', 'order_status_url'], 'needs_reconnect' => true, 'uses_buttons' => false],
            ['key' => 'shipment', 'template_key' => 'orderShipped', 'setting_key' => 'shipment_enabled', 'sent_at_key' => 'shipment_sent_at',
                'default_vars' => ['order_number', 'tracking_number', 'tracking_url'],
                'available_vars' => ['customer_name', 'order_number', 'tracking_number', 'tracking_url', 'order_status_url'], 'needs_reconnect' => false, 'uses_buttons' => false],
            ['key' => 'order_delivered', 'template_key' => 'orderDelivered', 'setting_key' => 'order_delivered_enabled', 'sent_at_key' => 'delivered_sent_at',
                'default_vars' => ['customer_name', 'order_number'],
                'available_vars' => ['customer_name', 'order_number', 'order_status_url'], 'needs_reconnect' => true, 'uses_buttons' => false],
            ['key' => 'cod', 'template_key' => 'codConfirmation', 'setting_key' => 'cod_enabled', 'sent_at_key' => 'cod_sent_at',
                'default_vars' => ['customer_name', 'order_number', 'order_total'],
                'available_vars' => ['customer_name', 'order_number', 'order_total', 'currency'], 'needs_reconnect' => false, 'uses_buttons' => true],
            ['key' => 'abandoned_cart', 'template_key' => 'abandonedCart', 'setting_key' => 'abandoned_cart_enabled', 'sent_at_key' => null,
                'default_vars' => ['customer_name', 'recovery_url'],
                'available_vars' => ['customer_name', 'recovery_url', 'order_total', 'currency'], 'needs_reconnect' => false, 'uses_buttons' => false],
        ];
    }

    public static function automationEvent(string $key): ?array
    {
        foreach (self::automationEvents() as $event) {
            if ($event['key'] === $key) {
                return $event;
            }
        }

        return null;
    }

    // ─── Config accessors ────────────────────────────────────────────────────

    public static function apiKey(): ?string
    {
        return config('services.shopify.api_key') ?: null;
    }

    public static function apiSecret(): ?string
    {
        return config('services.shopify.api_secret') ?: null;
    }

    public static function apiVersion(): string
    {
        return config('services.shopify.api_version') ?: '2025-07';
    }

    public static function scopes(): string
    {
        $configured = config('services.shopify.scopes');

        return $configured ?: implode(',', self::SCOPES);
    }

    public static function redirectUri(): string
    {
        return config('services.shopify.redirect_uri') ?: url('/api/v1/connectors/shopify/callback');
    }

    public static function webhookUrl(): string
    {
        return config('services.shopify.webhook_url') ?: url('/api/v1/connectors/shopify/webhook');
    }

    public static function appStoreUrl(): ?string
    {
        return config('services.shopify.app_store_url') ?: null;
    }

    public static function frontendUrl(): string
    {
        return rtrim((string) (config('services.frontend_url') ?: config('app.url')), '/');
    }

    public static function isConfigured(): bool
    {
        return (bool) (self::apiKey() && self::apiSecret());
    }

    /** Live servers bill real money; everything else creates Shopify test charges. */
    public static function isLiveEnvironment(): bool
    {
        return app()->environment(['production', 'staging']);
    }

    public static function authorizeUrl(string $shop): string
    {
        return "https://{$shop}/admin/oauth/authorize";
    }

    public static function tokenUrl(string $shop): string
    {
        return "https://{$shop}/admin/oauth/access_token";
    }

    public static function graphqlUrl(string $shop): string
    {
        return "https://{$shop}/admin/api/".self::apiVersion().'/graphql.json';
    }

    /**
     * Canonical "<name>.myshopify.com" domain. Accepts a bare handle, the full domain or a
     * pasted admin URL; throws on anything else (the value is interpolated into API URLs).
     */
    public static function normalizeShopDomain(?string $input): string
    {
        $shop = strtolower(trim((string) $input));
        if ($shop === '') {
            throw new ShopifyException('Shop domain is required.');
        }
        $shop = preg_replace('#^https?://#', '', $shop);
        $shop = trim(explode('/', $shop)[0]);
        $parts = explode('@', $shop);
        $shop = trim(explode(':', end($parts))[0]);
        if (! str_contains($shop, '.')) {
            $shop .= '.myshopify.com';
        }
        if (! preg_match('/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/', $shop)) {
            throw new ShopifyException('Enter your .myshopify.com store domain, not your custom domain. You can find it in your Shopify admin URL — admin.shopify.com/store/<name> means your domain is <name>.myshopify.com.');
        }

        return $shop;
    }
}
