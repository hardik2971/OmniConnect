<?php

namespace App\Models;

class CopilotMessage extends TenantModel
{
    protected function casts(): array
    {
        return ['data' => 'array', 'position' => 'integer'];
    }
}
