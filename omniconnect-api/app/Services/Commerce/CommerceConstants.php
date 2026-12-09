<?php

namespace App\Services\Commerce;

/** Order / checkout / catalog-automation constants (ported from the reference constants + config). */
final class CommerceConstants
{
    // ── Order ─────────────────────────────────────────────────────────
    public const ORDER_PENDING = 'pending';

    public const ORDER_PROCESSING = 'processing';

    public const ORDER_COMPLETED = 'completed';

    public const ORDER_CANCELLED = 'cancelled';

    public const ORDER_STATUSES = [self::ORDER_PENDING, self::ORDER_PROCESSING, self::ORDER_COMPLETED, self::ORDER_CANCELLED];

    /** Where an order came from: a WhatsApp catalog cart (null on older rows) or added by the merchant. */
    public const SOURCE_WHATSAPP = 'whatsapp';

    public const SOURCE_MANUAL = 'manual';

    public const PAYMENT_UNPAID = 'unpaid';

    public const PAYMENT_PAID = 'paid';

    public const PAYMENT_REFUNDED = 'refunded';

    public const PAYMENT_STATUSES = [self::PAYMENT_UNPAID, self::PAYMENT_PAID, self::PAYMENT_REFUNDED];

    public const METHOD_ONLINE = 'online';

    public const METHOD_COD = 'cod';

    public const PROVIDER_RAZORPAY = 'razorpay';

    public const PROVIDER_CREEM = 'creem';

    public const PROVIDERS = [self::PROVIDER_RAZORPAY, self::PROVIDER_CREEM];

    /** Seconds before a checkout still waiting on its order_placed delivery is released anyway. */
    public const ORDER_GATE_FALLBACK_SECS = 12;

    public const STALE_GATE_FLUSH_BATCH = 50;

    public const DEFAULT_ADDRESS_FLOW_NAME = 'Delivery address';

    // ── Checkout state machine ───────────────────────────────────────
    public const CHECKOUT_AWAITING_CONFIRMATION = 'awaiting_confirmation';

    public const CHECKOUT_AWAITING_PAYMENT = 'awaiting_payment';

    public const CHECKOUT_AWAITING_ADDRESS = 'awaiting_address';

    public const CHECKOUT_AWAITING_CHATBOT_ADDRESS = 'awaiting_chatbot_address';

    public const ADDRESS_WHATSAPP_FLOW = 'whatsapp_flow';

    public const ADDRESS_CHATBOT = 'chatbot';

    public const ADDRESS_TEXT = 'text';

    public const ADDRESS_METHODS = [self::ADDRESS_WHATSAPP_FLOW, self::ADDRESS_CHATBOT, self::ADDRESS_TEXT];

    public const COLLECTION_PAYMENT_LINK = 'payment_link';

    public const COLLECTION_QR_CODE = 'qr_code';

    public const COLLECTION_METHODS = [self::COLLECTION_PAYMENT_LINK, self::COLLECTION_QR_CODE];

    public const CHECKOUT_SETTINGS_DEFAULTS = [
        'online_enabled' => true,
        'cod_enabled' => false,
        'auto_send_payment_link' => false,
        'collect_address' => true,
        'address_capture_method' => self::ADDRESS_WHATSAPP_FLOW,
        'address_flow_id' => null,
        'address_bot_flow_id' => null,
        'cod_confirmation_required' => true,
        'cod_max_amount' => null,
        'payment_link_expiry_hours' => null,
        'online_collection_method' => self::COLLECTION_PAYMENT_LINK,
        'online_payment_provider' => self::PROVIDER_RAZORPAY,
        // Store currency for products and orders; null = derived from the business (currencyForBusiness()).
        'currency' => null,
    ];

    // ── Store currency ───────────────────────────────────────────────
    /** ISO 4217 currencies a store / product can be priced in (all supported by WhatsApp catalogs). */
    public const CURRENCIES = [
        'INR', 'USD', 'EUR', 'GBP', 'AED', 'SAR', 'QAR', 'KWD', 'BHD', 'OMR', 'SGD', 'MYR', 'IDR', 'THB', 'PHP',
        'VND', 'JPY', 'KRW', 'CNY', 'HKD', 'TWD', 'AUD', 'NZD', 'CAD', 'MXN', 'BRL', 'ARS', 'CLP', 'COP', 'PEN',
        'ZAR', 'NGN', 'KES', 'EGP', 'TRY', 'ILS', 'PKR', 'BDT', 'LKR', 'NPR', 'CHF', 'SEK', 'NOK', 'DKK', 'PLN',
    ];

    public const DEFAULT_CURRENCY = 'INR';

    /** Country (ISO-2 code or English name, lower-case) => currency, for deriving the store currency. */
    public const COUNTRY_CURRENCY = [
        'in' => 'INR', 'india' => 'INR', 'us' => 'USD', 'usa' => 'USD', 'united states' => 'USD',
        'gb' => 'GBP', 'uk' => 'GBP', 'united kingdom' => 'GBP', 'ae' => 'AED', 'uae' => 'AED', 'united arab emirates' => 'AED',
        'sa' => 'SAR', 'saudi arabia' => 'SAR', 'sg' => 'SGD', 'singapore' => 'SGD', 'my' => 'MYR', 'malaysia' => 'MYR',
        'id' => 'IDR', 'indonesia' => 'IDR', 'au' => 'AUD', 'australia' => 'AUD', 'ca' => 'CAD', 'canada' => 'CAD',
        'br' => 'BRL', 'brazil' => 'BRL', 'mx' => 'MXN', 'mexico' => 'MXN', 'za' => 'ZAR', 'south africa' => 'ZAR',
        'ng' => 'NGN', 'nigeria' => 'NGN', 'ke' => 'KES', 'kenya' => 'KES', 'pk' => 'PKR', 'pakistan' => 'PKR',
        'bd' => 'BDT', 'bangladesh' => 'BDT', 'lk' => 'LKR', 'sri lanka' => 'LKR', 'np' => 'NPR', 'nepal' => 'NPR',
        'de' => 'EUR', 'germany' => 'EUR', 'fr' => 'EUR', 'france' => 'EUR', 'es' => 'EUR', 'spain' => 'EUR',
        'it' => 'EUR', 'italy' => 'EUR', 'nl' => 'EUR', 'netherlands' => 'EUR', 'ie' => 'EUR', 'ireland' => 'EUR',
    ];

    /** Timezone => currency, the fallback when the business has no (known) country. */
    public const TIMEZONE_CURRENCY = [
        'Asia/Kolkata' => 'INR', 'Asia/Calcutta' => 'INR', 'Asia/Dubai' => 'AED', 'Asia/Riyadh' => 'SAR',
        'Asia/Singapore' => 'SGD', 'Asia/Kuala_Lumpur' => 'MYR', 'Asia/Jakarta' => 'IDR', 'Europe/London' => 'GBP',
        'Asia/Karachi' => 'PKR', 'Asia/Dhaka' => 'BDT', 'Asia/Colombo' => 'LKR', 'Asia/Kathmandu' => 'NPR',
        'Africa/Lagos' => 'NGN', 'Africa/Nairobi' => 'KES', 'Africa/Johannesburg' => 'ZAR', 'America/Sao_Paulo' => 'BRL',
        'America/Mexico_City' => 'MXN', 'Australia/Sydney' => 'AUD', 'America/Toronto' => 'CAD',
        'America/New_York' => 'USD', 'America/Chicago' => 'USD', 'America/Denver' => 'USD', 'America/Los_Angeles' => 'USD',
    ];

    /** The currency a business sells in when it has not chosen one: by country, then timezone, else INR. */
    public static function currencyForBusiness(?\App\Models\Business $business): string
    {
        $country = strtolower(trim((string) ($business?->country ?? '')));
        if ($country !== '' && isset(self::COUNTRY_CURRENCY[$country])) {
            return self::COUNTRY_CURRENCY[$country];
        }
        $tz = (string) ($business?->timezone ?? '');
        if (isset(self::TIMEZONE_CURRENCY[$tz])) {
            return self::TIMEZONE_CURRENCY[$tz];
        }

        return str_starts_with($tz, 'Europe/') ? 'EUR' : self::DEFAULT_CURRENCY;
    }

    // ── Product ──────────────────────────────────────────────────────
    public const PRODUCT_PRICE_MAX = 99_999_999.99;

    public const PRODUCT_DESCRIPTION_MAX_LENGTH = 4096;

    public const PRODUCT_AVAILABILITY = ['in_stock', 'out_of_stock'];

    // ── Catalog ──────────────────────────────────────────────────────
    public const CATALOG_ID_PATTERN = '/^[0-9]{5,20}$/';

    // ── Catalog-order automations ────────────────────────────────────
    public const VARIABLES = [
        'customer_name' => 'Customer name',
        'order_number' => 'Order number',
        'order_total' => 'Order total',
        'currency' => 'Currency',
        'payment_url' => 'Payment link',
    ];

    public const DEFAULT_CATALOG_SETTINGS = [
        'order_placed_enabled' => true,
        'order_processing_enabled' => false,
        'order_completed_enabled' => false,
        'order_cancelled_enabled' => false,
        'payment_link_enabled' => true,
        'payment_received_enabled' => true,
        'refund_enabled' => true,
    ];

    /** Order status → automation event (only statuses that notify). */
    public const STATUS_EVENT_KEY = [
        self::ORDER_PROCESSING => 'order_processing',
        self::ORDER_COMPLETED => 'order_completed',
        self::ORDER_CANCELLED => 'order_cancelled',
    ];

    /** Built-in UTILITY templates auto-provisioned into the merchant's WhatsApp account. */
    public static function templateDefinitions(): array
    {
        $body = fn (string $text, array $example) => [[
            'type' => 'BODY', 'text' => $text, 'example' => ['body_text' => [$example]],
        ]];

        return [
            ['key' => 'order_placed', 'name' => 'catalog_order_placed', 'label' => 'Order placed',
                'components' => $body("Hi {{1}}, thanks for your order! 🛒\n\nOrder number: {{2}}\nOrder total: {{3}}\n\nWe have received it and will keep you posted right here.", ['Dhruvik', '#0A9BA072', 'INR 53.99'])],
            ['key' => 'payment_link', 'name' => 'catalog_payment_link', 'label' => 'Payment link',
                'components' => $body("Hi {{1}}, here is the payment link for your order {{2}} ({{3}}):\n{{4}}\n\nComplete the payment to confirm your order.", ['Dhruvik', '#0A9BA072', 'INR 53.99', 'https://rzp.io/i/AbCd123'])],
            ['key' => 'payment_received', 'name' => 'catalog_payment_received', 'label' => 'Payment received',
                'components' => $body("Hi {{1}}, we have received your payment for order {{2}}. ✅\n\nAmount paid: {{3}}\n\nThank you! We are now getting your order ready.", ['Dhruvik', '#0A9BA072', 'INR 53.99'])],
            ['key' => 'order_processing', 'name' => 'catalog_order_processing', 'label' => 'Order processing',
                'components' => $body("Hi {{1}}, good news — your order {{2}} is now being prepared. 📦\n\nWe will let you know as soon as it is on the way.", ['Dhruvik', '#0A9BA072'])],
            ['key' => 'order_completed', 'name' => 'catalog_order_completed', 'label' => 'Order completed',
                'components' => $body("Hi {{1}}, your order {{2}} is complete and on its way! 🚚\n\nThank you for shopping with us.", ['Dhruvik', '#0A9BA072'])],
            ['key' => 'order_cancelled', 'name' => 'catalog_order_cancelled', 'label' => 'Order cancelled',
                'components' => $body("Hi {{1}}, your order {{2}} has been cancelled.\n\nIf this was not expected, reply here and we will help.", ['Dhruvik', '#0A9BA072'])],
            ['key' => 'refund', 'name' => 'catalog_refund', 'label' => 'Refund processed',
                'components' => $body("Hi {{1}}, your refund of {{2}} for order {{3}} has been processed. ✅\n\nIt will be credited back to your original payment method within a few business days.", ['Dhruvik', 'INR 53.99', '#0A9BA072'])],
        ];
    }

    public const TEMPLATE_LANGUAGE = 'en_US';

    public const TEMPLATE_CATEGORY = 'UTILITY';

    /** event key => [template key, setting key, default vars, available vars] */
    public const EVENTS = [
        'order_placed' => ['template' => 'catalog_order_placed', 'setting' => 'order_placed_enabled',
            'default_vars' => ['customer_name', 'order_number', 'order_total'],
            'available_vars' => ['customer_name', 'order_number', 'order_total', 'currency']],
        'order_processing' => ['template' => 'catalog_order_processing', 'setting' => 'order_processing_enabled',
            'default_vars' => ['customer_name', 'order_number'],
            'available_vars' => ['customer_name', 'order_number', 'order_total', 'currency']],
        'order_completed' => ['template' => 'catalog_order_completed', 'setting' => 'order_completed_enabled',
            'default_vars' => ['customer_name', 'order_number'],
            'available_vars' => ['customer_name', 'order_number', 'order_total', 'currency']],
        'order_cancelled' => ['template' => 'catalog_order_cancelled', 'setting' => 'order_cancelled_enabled',
            'default_vars' => ['customer_name', 'order_number'],
            'available_vars' => ['customer_name', 'order_number', 'order_total', 'currency']],
        'payment_link' => ['template' => 'catalog_payment_link', 'setting' => 'payment_link_enabled',
            'default_vars' => ['customer_name', 'order_number', 'order_total', 'payment_url'],
            'available_vars' => ['customer_name', 'order_number', 'order_total', 'currency', 'payment_url']],
        'payment_received' => ['template' => 'catalog_payment_received', 'setting' => 'payment_received_enabled',
            'default_vars' => ['customer_name', 'order_number', 'order_total'],
            'available_vars' => ['customer_name', 'order_number', 'order_total', 'currency', 'payment_url']],
        'refund' => ['template' => 'catalog_refund', 'setting' => 'refund_enabled',
            'default_vars' => ['customer_name', 'order_total', 'order_number'],
            'available_vars' => ['customer_name', 'order_number', 'order_total', 'currency', 'payment_url']],
    ];
}
