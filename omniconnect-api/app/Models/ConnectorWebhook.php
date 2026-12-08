<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/** Customer-configured outgoing webhook. `secret` signs every delivery (HMAC-SHA256). */
class ConnectorWebhook extends TenantModel
{
    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return [
            'event_types' => 'array',
            'secret' => 'encrypted',
        ];
    }

    public function logs(): HasMany
    {
        return $this->hasMany(ConnectorWebhookLog::class);
    }
}
