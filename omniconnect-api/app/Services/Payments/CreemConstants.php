<?php

namespace App\Services\Payments;

/** Merchant-owned Creem constants (Commerce). Amounts are in CENTS, currency USD/EUR. */
final class CreemConstants
{
    public const LIVE_API_URL = 'https://api.creem.io';

    public const TEST_API_URL = 'https://test-api.creem.io';

    public const HTTP_TIMEOUT = 20;

    public const TEST_KEY_PREFIX = 'creem_test_';

    public const META_WABA_ID = 'waba_id';

    public const META_PAYMENT_REQUEST_ID = 'payment_request_id';

    public const META_ORDER_ID = 'order_id';

    public const META_SOURCE = 'source';

    public const MIN_CHECKOUT_CENTS = 100;

    public const MAX_CHECKOUT_CENTS = 99_999_999;

    public const MIN_PRODUCT_PRICE_CENTS = 100;

    public const WEBHOOK_EVENTS = ['checkout.completed', 'refund.created', 'dispute.created'];

    public const WEBHOOK_STALE_AFTER_SECS = 60;

    public const RECONCILE_BATCH = 200;

    public const EXPIRY_GRACE_SECS = 120;

    public const BLIND_EXPIRY_GRACE_SECS = 12 * 3600;

    public const REQUEST_DEFAULT_EXPIRY_MINUTES = 30;

    public const REQUEST_MAX_EXPIRY_MINUTES = 7 * 24 * 60;

    public const TRANSACTION_PAGE_SIZE = 50;

    public const TRANSACTION_MAX_PAGES = 20;

    public const QR_CAPTION_MAX_LENGTH = 1024;

    public const CONTAINER_PRODUCT_NAME = 'Customer payment';

    public const CONTAINER_PRODUCT_DESCRIPTION = 'Ad-hoc payments collected over WhatsApp. The amount is set per checkout.';

    /** Public frontend page the customer lands on after paying. */
    public const PAYMENT_COMPLETE_PATH = '/pay/complete';

    public const NOT_CONNECTED_MESSAGE = 'Connect your Creem account under Commerce → Creem Payments to collect payments.';

    public const WINDOW_CLOSED_MESSAGE = 'This customer has not messaged in the last 24 hours, so WhatsApp will not accept a payment request. Ask them to reply first.';

    public const PARTIAL_REFUND_MESSAGE = 'Creem only supports refunding a payment in full. Refund the whole amount, or issue the difference outside Creem.';

    public const TAX_CATEGORY_REQUIRED_MESSAGE = 'Choose what this payment is for so Creem can apply the right tax treatment.';

    public const CURRENCIES = ['USD', 'EUR'];

    public const TAX_MODES = ['inclusive', 'exclusive'];

    public const TAX_CATEGORIES = ['saas', 'digital-goods-service', 'ebooks'];
}
