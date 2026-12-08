<?php

namespace App\Models;

class NotificationPreference extends TenantModel
{
    protected function casts(): array
    {
        return [
            'muted_types' => 'array',
            'allow_desktop' => 'boolean',
            'allow_sound' => 'boolean',
            'msg_received_desktop' => 'boolean',
            'msg_received_sound' => 'boolean',
            'chat_initiated_desktop' => 'boolean',
            'chat_initiated_sound' => 'boolean',
            'assigned_agent_desktop' => 'boolean',
            'assigned_agent_sound' => 'boolean',
            'assigned_team_desktop' => 'boolean',
            'assigned_team_sound' => 'boolean',
            'assigned_message_desktop' => 'boolean',
            'assigned_message_sound' => 'boolean',
            'call_sound' => 'boolean',
            'available_to_take_calls' => 'boolean',
            'in_app_enabled' => 'boolean',
        ];
    }
}
