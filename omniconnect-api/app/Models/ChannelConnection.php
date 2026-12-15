<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/** A Telegram bot, SMS number, Facebook Page or Instagram account whose messages arrive in the inbox. */
class ChannelConnection extends TenantModel
{
    public const CONNECTED = 'connected';

    public const DISCONNECTED = 'disconnected';

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array', 'details' => 'array', 'last_inbound_at' => 'datetime'];
    }

    public function identities(): HasMany
    {
        return $this->hasMany(ChannelIdentity::class);
    }

    public function secret(string $key): string
    {
        return (string) ($this->credentials[$key] ?? '');
    }
}
