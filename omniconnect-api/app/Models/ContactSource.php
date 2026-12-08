<?php

namespace App\Models;

class ContactSource extends TenantModel
{
    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
        ];
    }
}
