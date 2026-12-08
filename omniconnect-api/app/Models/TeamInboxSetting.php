<?php

namespace App\Models;

class TeamInboxSetting extends TenantModel
{
    protected $table = 'team_inbox_settings';

    protected function casts(): array
    {
        return [
            'show_agent_name' => 'boolean',
            'show_typing_indicator' => 'boolean',
            'enable_whatsapp_call' => 'boolean',
            'auto_assignment_enabled' => 'boolean',
        ];
    }
}
