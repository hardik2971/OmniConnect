<?php

namespace App\Services\Payments;

/**
 * Razorpay (merchant-owned) payment-collection constants + shared payment enums.
 * Money is collected on the MERCHANT's own Razorpay account; amounts are in paise.
 */
final class PaymentConstants
{
    public const RAZORPAY_API_URL = 'https://api.razorpay.com/v1';

    public const HTTP_TIMEOUT = 20;

    /** Razorpay's minimum chargeable amount, in paise. */
    public const MIN_PAYMENT_PAISE = 100;

    /** Events a merchant must subscribe to on the webhook they create in their dashboard. */
    public const RAZORPAY_WEBHOOK_EVENTS = [
        'qr_code.credited',
        'qr_code.closed',
        'payment_link.paid',
        'payment_link.expired',
        'payment_link.cancelled',
    ];

    /** Webhook rows still `received` after this many seconds are re-processed by the reconcile run. */
    public const WEBHOOK_STALE_AFTER_SECS = 60;

    public const RECONCILE_BATCH = 200;

    /** Grace past expires_at before the reconcile expires a request it could read. */
    public const EXPIRY_GRACE_SECS = 120;

    /** Grace before expiring a request Razorpay would not tell us about (rotated key / outage). */
    public const BLIND_EXPIRY_GRACE_SECS = 12 * 3600;

    public const REQUEST_DEFAULT_EXPIRY_MINUTES = 30;

    public const REQUEST_MAX_EXPIRY_MINUTES = 7 * 24 * 60;

    public const QR_MIN_CLOSE_BY_SECS = 2 * 60;

    public const QR_MAX_CLOSE_BY_SECS = 2 * 60 * 60;

    public const LINK_MIN_EXPIRE_SECS = 16 * 60;

    public const LINK_MAX_EXPIRE_SECS = 180 * 24 * 60 * 60;

    public const NOT_CONNECTED_MESSAGE = 'Connect your Razorpay account under Commerce → Payments to collect payments.';

    public const WINDOW_CLOSED_MESSAGE = 'This customer has not messaged in the last 24 hours, so WhatsApp will not accept a payment request. Ask them to reply first.';

    public const EXPIRY_LOCKED_MESSAGE = 'Razorpay fixes the expiry of a single-use QR code when it is created and offers no way to change it. Close this one and create another instead.';

    public const QR_CODES_DISABLED_MESSAGE = 'QR Codes is not enabled on your Razorpay account. Ask Razorpay to enable it, or send a payment link instead.';

    public const NOTE_WABA_ID = 'waba_id';

    public const NOTE_PAYMENT_REQUEST_ID = 'payment_request_id';

    public const NOTE_ORDER_ID = 'order_id';

    // ── Shared enums (string values identical to the reference) ─────────────
    public const KIND_QR_CODE = 'qr_code';

    public const KIND_PAYMENT_LINK = 'payment_link';

    public const KINDS = [self::KIND_QR_CODE, self::KIND_PAYMENT_LINK];

    public const USAGE_SINGLE = 'single_use';

    public const USAGE_MULTIPLE = 'multiple_use';

    public const USAGES = [self::USAGE_SINGLE, self::USAGE_MULTIPLE];

    /** Buyer receipt page on the front end (FRONTEND_URL), shared by both providers. */
    public const PAYMENT_COMPLETE_PATH = '/pay/complete';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAID = 'paid';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    public const REQUEST_STATUSES = [self::STATUS_ACTIVE, self::STATUS_PAID, self::STATUS_EXPIRED, self::STATUS_CANCELLED];

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_ORDER = 'order';

    public const SOURCE_BOT = 'bot';

    public const SOURCE_RULE = 'rule';

    public const SOURCES = [self::SOURCE_MANUAL, self::SOURCE_ORDER, self::SOURCE_BOT, self::SOURCE_RULE];

    public const RECORD_CAPTURED = 'captured';

    public const RECORD_PARTIALLY_REFUNDED = 'partially_refunded';

    public const RECORD_REFUNDED = 'refunded';

    public const RECORD_DISPUTED = 'disputed';

    public const RECORD_STATUSES = [self::RECORD_CAPTURED, self::RECORD_PARTIALLY_REFUNDED, self::RECORD_REFUNDED, self::RECORD_DISPUTED];

    public const WEBHOOK_RECEIVED = 'received';

    public const WEBHOOK_PROCESSED = 'processed';

    public const WEBHOOK_IGNORED = 'ignored';

    public const WEBHOOK_FAILED = 'failed';

    /** Connector-webhook event name fired on every newly captured payment. */
    public const EVENT_PAYMENT_CAPTURED = 'payment.captured';

    public const BRANCH_PAID = 'paid';

    public const BRANCH_EXPIRED = 'expired';
}
