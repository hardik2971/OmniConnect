<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A chatbot flow (graph of BotNode + BotEdge) built in the bot builder. */
class BotFlow extends TenantModel
{
    /**
     * What starts a live flow. `manual` = only a rule, an agent or another chatbot.
     * `phone_call` = a voice flow: it answers the phone lines linked to it and never runs on chats.
     */
    public const TRIGGERS = ['keyword', 'any_message', 'first_message', 'checkout_abandoned', 'manual', self::PHONE_CALL];

    public const PHONE_CALL = 'phone_call';

    protected $attributes = ['trigger_type' => 'keyword'];

    protected function casts(): array
    {
        return [
            'trigger_keywords' => 'array',
            'is_active' => 'boolean',
            'draft_graph' => 'array',
            'draft_updated_at' => 'datetime',
        ];
    }

    public function isVoice(): bool
    {
        return $this->trigger_type === self::PHONE_CALL;
    }

    /** The phone lines a voice flow answers. */
    public function phoneLines(): HasMany
    {
        return $this->hasMany(PhoneLine::class, 'bot_flow_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function nodes(): HasMany
    {
        return $this->hasMany(BotNode::class, 'flow_id');
    }

    public function edges(): HasMany
    {
        return $this->hasMany(BotEdge::class, 'flow_id');
    }

    public function media(): HasMany
    {
        return $this->hasMany(BotMedia::class, 'flow_id');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(ConversationBotSession::class, 'flow_id');
    }
}
