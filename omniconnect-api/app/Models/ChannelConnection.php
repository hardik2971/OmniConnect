<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/** A Telegram bot, SMS number, Facebook Page, Instagram account or mailbox whose messages arrive in the inbox. */
class ChannelConnection extends TenantModel
{
    public const CONNECTED = 'connected';

    public const DISCONNECTED = 'disconnected';

    protected $hidden = ['credentials', 'sync_state'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array', 'details' => 'array', 'last_inbound_at' => 'datetime', 'is_enabled' => 'boolean', 'sync_state' => 'array'];
    }

    public function identities(): HasMany
    {
        return $this->hasMany(ChannelIdentity::class);
    }

    /** Switched off: messages still arrive in the inbox, but nothing is sent and no automation answers. */
    public function isEnabled(): bool
    {
        return $this->is_enabled !== false;
    }

    public function secret(string $key): string
    {
        return (string) ($this->credentials[$key] ?? '');
    }
}
