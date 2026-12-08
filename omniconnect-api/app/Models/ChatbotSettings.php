<?php

namespace App\Models;

/** Account-level chatbot settings (fallback message, inactivity timer, default flow). One row per business. */
class ChatbotSettings extends TenantModel
{
    protected $table = 'chatbot_settings';

    public const DEFAULTS = [
        'fallback_enabled' => false,
        'fallback_message' => null,
        'fallback_max_triggers' => 3,
        'timer_minutes' => 0,
        'exit_notification_enabled' => false,
        'exit_notification_message' => null,
        'exit_notification_minutes_before' => 5,
        'default_flow_id' => null,
    ];

    protected function casts(): array
    {
        return [
            'fallback_enabled' => 'boolean',
            'fallback_max_triggers' => 'integer',
            'timer_minutes' => 'integer',
            'exit_notification_enabled' => 'boolean',
            'exit_notification_minutes_before' => 'integer',
        ];
    }
}
