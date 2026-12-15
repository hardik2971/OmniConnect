<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A voice bot calls a list of contacts, one after another, within the chosen hours. */
class VoiceCampaign extends TenantModel
{
    public const STATUSES = ['scheduled', 'running', 'paused', 'finished', 'cancelled'];

    protected function casts(): array
    {
        return ['audience' => 'array', 'call_days' => 'array', 'scheduled_at' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime',
            'consent_confirmed_at' => 'datetime', 'calls_per_minute' => 'integer', 'max_attempts' => 'integer', 'retry_minutes' => 'integer'];
    }

    public function bot(): BelongsTo
    {
        return $this->belongsTo(VoiceBot::class, 'voice_bot_id');
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(PhoneLine::class, 'phone_line_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function people(): HasMany
    {
        return $this->hasMany(VoiceCampaignContact::class);
    }
}
