<?php

namespace App\Models;

class PhoneCallTurn extends TenantModel
{
    protected function casts(): array
    {
        return ['is_ai' => 'boolean', 'position' => 'integer'];
    }
}
