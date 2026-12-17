<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An AI agent that speaks on the phone. */
class VoiceBot extends TenantModel
{
    protected $attributes = ['is_active' => true, 'max_minutes' => 5, 'temperature' => 0.4];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'max_minutes' => 'integer', 'temperature' => 'float'];
    }

    public function aiChatbot(): BelongsTo
    {
        return $this->belongsTo(AiChatbot::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PhoneLine::class);
    }

    public function calls(): HasMany
    {
        return $this->hasMany(PhoneCall::class);
    }
}
