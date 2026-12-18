<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A phone number at Twilio (answered by a voice bot or a voice flow) or at Exotel (calls ring the team's own phones;
 * no bots, flows or campaigns there: Exotel can't run them).
 */
class PhoneLine extends TenantModel
{
    public const CONNECTED = 'connected';

    public const DISCONNECTED = 'disconnected';

    public const TWILIO = 'twilio';

    public const EXOTEL = 'exotel';

    public const PROVIDERS = [self::TWILIO, self::EXOTEL];

    /** Said by every Twilio-only feature asked of an Exotel line. */
    public const EXOTEL_ONLY_CALLS = 'Exotel numbers ring your team\'s phones; voice bots, voice flows and voice campaigns work only with Twilio numbers.';

    protected $hidden = ['credentials'];

    protected $attributes = ['provider' => self::TWILIO];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array', 'record_calls' => 'boolean', 'settings' => 'array'];
    }

    public function isExotel(): bool
    {
        return $this->provider === self::EXOTEL;
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return ($this->settings ?? [])[$key] ?? $default;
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
