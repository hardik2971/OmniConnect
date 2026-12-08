<?php

namespace App\Models;

/** A merchant's own Razorpay account (keys encrypted at rest). One per business. */
class RazorpayConnection extends TenantModel
{
    protected $hidden = ['key_id_encrypted', 'key_secret_encrypted', 'webhook_secret_encrypted'];

    protected function casts(): array
    {
        return [
            'key_id_encrypted' => 'encrypted',
            'key_secret_encrypted' => 'encrypted',
            'webhook_secret_encrypted' => 'encrypted',
            'qr_codes_enabled' => 'boolean',
            'last_checked_at' => 'datetime',
            'last_webhook_at' => 'datetime',
        ];
    }
}
