<?php

namespace App\Models;

class ContactAttributeMaterial extends TenantModel
{
    protected function casts(): array
    {
        return [
            'attributes' => 'array',
        ];
    }
}
