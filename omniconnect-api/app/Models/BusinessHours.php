<?php

namespace App\Models;

class BusinessHours extends TenantModel
{
    protected $table = 'business_hours';

    protected function casts(): array
    {
        return [
            'working_hours_config' => 'array',
        ];
    }
}
