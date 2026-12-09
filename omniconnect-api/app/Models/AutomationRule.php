<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An automation rule (table `rules`): trigger_type + filter_conditions + one action.
 * Built-in rules may only change their reply (action_config) and is_active.
 */
class AutomationRule extends TenantModel
{
    protected $table = 'rules';

    public const TRIGGER_NEW_MESSAGE = 'new-message';
    public const TRIGGER_ATTRIBUTE_ADDED = 'attribute-added';
    public const TRIGGER_ATTRIBUTE_CHANGED = 'attribute-changed';
    public const TRIGGER_CUSTOMER_UNRESPONSIVE = 'customer-is-unresponsive';
    public const TRIGGER_PAYMENT_RECEIVED = 'payment-received';

    public const TRIGGER_TYPES = [
        self::TRIGGER_NEW_MESSAGE,
        self::TRIGGER_ATTRIBUTE_ADDED,
        self::TRIGGER_ATTRIBUTE_CHANGED,
        self::TRIGGER_CUSTOMER_UNRESPONSIVE,
        self::TRIGGER_PAYMENT_RECEIVED,
    ];

    public const ATTRIBUTE_TRIGGER_TYPES = [self::TRIGGER_ATTRIBUTE_ADDED, self::TRIGGER_ATTRIBUTE_CHANGED];

    public const ACTION_SEND_TEMPLATE_MESSAGE = 'send-template-message';
    public const ACTION_SEND_MESSAGE = 'send-message';
    public const ACTION_START_CHATBOT = 'start-chatbot';
    public const ACTION_UPDATE_CONTACT_ATTRIBUTE = 'update-contact-attribute';
    public const ACTION_ROUTE_CHAT = 'route-chat';
    public const ACTION_START_SEQUENCE = 'start-sequence';
    public const ACTION_START_AI_AGENT = 'start-ai-agent';
    public const ACTION_SEND_NOTIFICATION = 'send-notification';
    public const ACTION_SEND_CATALOG = 'send-catalog';
    public const ACTION_SEND_PAYMENT_REQUEST = 'send-payment-request';
    public const ACTION_SEND_CREEM_PAYMENT_REQUEST = 'send-creem-payment-request';
    public const ACTION_APPEND_GOOGLE_SHEET = 'append-google-sheet';

    public const ACTION_TYPES = [
        self::ACTION_SEND_TEMPLATE_MESSAGE,
        self::ACTION_SEND_MESSAGE,
        self::ACTION_START_CHATBOT,
        self::ACTION_UPDATE_CONTACT_ATTRIBUTE,
        self::ACTION_ROUTE_CHAT,
        self::ACTION_START_SEQUENCE,
        self::ACTION_START_AI_AGENT,
        self::ACTION_SEND_NOTIFICATION,
        self::ACTION_SEND_CATALOG,
        self::ACTION_SEND_PAYMENT_REQUEST,
        self::ACTION_SEND_CREEM_PAYMENT_REQUEST,
        self::ACTION_APPEND_GOOGLE_SHEET,
    ];

    protected $attributes = [
        'is_active' => false,
        'built_in' => false,
        'execution_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'filter_conditions' => 'array',
            'action_config' => 'array',
            'is_active' => 'boolean',
            'built_in' => 'boolean',
            'execution_count' => 'integer',
            'last_executed_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Sort priority from filter_conditions.priority (lower runs first, default 100). */
    public function priority(): float
    {
        $p = $this->filter_conditions['priority'] ?? null;

        return is_numeric($p) ? (float) $p : 100.0;
    }
}
