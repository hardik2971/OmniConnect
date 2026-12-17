<?php

namespace App\Models;

class HubspotConnection extends TenantModel
{
    protected $hidden = ['access_token_encrypted', 'refresh_token_encrypted'];

    protected function casts(): array
    {
        return [
            'access_token_encrypted' => 'encrypted',
            'refresh_token_encrypted' => 'encrypted',
            'expiry_date' => 'datetime',
            'field_map' => 'array',
        ];
    }
}
