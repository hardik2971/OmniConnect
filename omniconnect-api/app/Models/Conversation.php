<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** status: open | pending | solved. One WhatsApp conversation per contact (reopened rather than duplicated). */
class Conversation extends TenantModel
{
    /** 24h customer-service window (WhatsApp). */
    public const WINDOW_HOURS = 24;

    protected function casts(): array
    {
        return [
            'is_bot_active' => 'boolean',
            'ai_agent_active' => 'boolean',
            'is_favorite' => 'boolean',
            'is_expired' => 'boolean',
            'last_message_at' => 'datetime',
            'last_inbound_at' => 'datetime',
            'window_expires_at' => 'datetime',
            'expired_at' => 'datetime',
            'assigned_at' => 'datetime',
            'first_response_at' => 'datetime',
            'resolved_at' => 'datetime',
            'ai_summary_generated_at' => 'datetime',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** All teams the conversation is routed to (team_id holds the primary one). */
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class, 'conversation_teams')->withPivot(['id', 'business_id'])->withTimestamps();
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function notes(): HasMany
    {
        return $this->hasMany(ConversationNote::class);
    }

    public function pins(): HasMany
    {
        return $this->hasMany(ConversationPin::class);
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'conversation_tag')->using(ConversationTagLink::class)->withPivot('id')->withTimestamps();
    }

    /** True while the 24h customer-service window is open (free-form messages allowed). */
    public function isWindowOpen(): bool
    {
        return $this->window_expires_at !== null && $this->window_expires_at->isFuture();
    }

    /** open | expired | awaiting_reply (customer never wrote). */
    public function windowState(): string
    {
        if ($this->last_inbound_at === null) {
            return 'awaiting_reply';
        }

        return $this->isWindowOpen() ? 'open' : 'expired';
    }
}
