<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An AI agent with its own instructions, knowledge base and tone. */
class AiChatbot extends TenantModel
{
    protected $attributes = ['is_active' => true, 'is_default' => false, 'store_data_enabled' => false, 'temperature' => 0.3];

    protected function casts(): array
    {
        return ['temperature' => 'float', 'store_data_enabled' => 'boolean', 'is_active' => 'boolean', 'is_default' => 'boolean'];
    }

    public function knowledgeBase(): BelongsTo
    {
        return $this->belongsTo(KnowledgeBase::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(AiChatbotLog::class);
    }

    public function voiceBots(): HasMany
    {
        return $this->hasMany(VoiceBot::class);
    }
}
