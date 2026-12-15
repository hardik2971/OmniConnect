<?php

namespace App\Models;

/** An outside account this business signed in to. One per provider (see OAuthAccountService::PROVIDERS). */
class ConnectedAccount extends TenantModel
{
    protected $hidden = ['access_token_encrypted', 'refresh_token_encrypted'];

    protected function casts(): array
    {
        return [
            'access_token_encrypted' => 'encrypted',
            'refresh_token_encrypted' => 'encrypted',
            'expires_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'settings' => 'array',
        ];
    }
}
