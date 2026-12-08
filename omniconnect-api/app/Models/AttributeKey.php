<?php

namespace App\Models;

class AttributeKey extends TenantModel
{
    protected function casts(): array
    {
        return [
            'options' => 'array',
        ];
    }
}
