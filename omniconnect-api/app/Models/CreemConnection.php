<?php

namespace App\Models;

/** A merchant's own Creem account (key + webhook secret encrypted). One per business. */
class CreemConnection extends TenantModel
{
    protected $hidden = ['api_key_encrypted', 'webhook_secret_encrypted'];

    protected function casts(): array
    {
        return [
            'api_key_encrypted' => 'encrypted',
            'webhook_secret_encrypted' => 'encrypted',
            'tax_categories' => 'array',
            'container_products' => 'array',
            'last_checked_at' => 'datetime',
            'last_webhook_at' => 'datetime',
        ];
    }
}
