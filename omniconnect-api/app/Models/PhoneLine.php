<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A phone number at Twilio, answered by a voice bot. */
class PhoneLine extends TenantModel
{
    public const CONNECTED = 'connected';

    public const DISCONNECTED = 'disconnected';

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array', 'record_calls' => 'boolean'];
    }

    public function bot(): BelongsTo
    {
        return $this->belongsTo(VoiceBot::class, 'voice_bot_id');
    }

    /** A voice flow answering the line instead of a voice bot. */
    public function flow(): BelongsTo
    {
        return $this->belongsTo(BotFlow::class, 'bot_flow_id');
    }

    public function secret(string $key): string
    {
        return (string) ($this->credentials[$key] ?? '');
    }
}
