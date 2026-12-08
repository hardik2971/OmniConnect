<?php

namespace App\Models;

class MessageTemplateButtonAction extends TenantModel
{
    protected function casts(): array
    {
        return [
            'action_config' => 'array',
            'is_active' => 'boolean',
        ];
    }
}
