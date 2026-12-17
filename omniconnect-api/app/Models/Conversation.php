<?php

namespace App\Models;

use App\Services\Inbox\ChannelAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * status: open | pending | solved. One conversation per contact and channel (reopened rather than duplicated).
 * A deleted chat keeps its row, because calls and reports point at it, and comes back empty when the customer writes again.
 */
class Conversation extends TenantModel
{
    use SoftDeletes;

    public const WHATSAPP = 'whatsapp';

    public const WEBCHAT = 'webchat';

    public const TELEGRAM = 'telegram';

    public const SMS = 'sms';

    public const MESSENGER = 'messenger';

    public const INSTAGRAM = 'instagram';

    public const EMAIL = 'email';

    /** Every channel and the name people know it by. */
    public const CHANNELS = [
        self::WHATSAPP => 'WhatsApp', self::WEBCHAT => 'Website', self::TELEGRAM => 'Telegram',
        self::SMS => 'SMS', self::MESSENGER => 'Messenger', self::INSTAGRAM => 'Instagram',
        self::EMAIL => 'Email',
    ];

    /** Channels that only allow answers for 24 hours after the customer's last message. */
    public const WINDOW_CHANNELS = [self::WHATSAPP, self::MESSENGER, self::INSTAGRAM];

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
            'history_from' => 'datetime:Y-m-d H:i:s.u',
        ];
    }

    /** Microseconds, so a message sent right after the chat was deleted isn't hidden with the old ones. */
    public function setHistoryFromAttribute(mixed $value): void
    {
        $this->attributes['history_from'] = $value === null ? null : Carbon::parse($value)->format('Y-m-d H:i:s.u');
    }

    /** Only the chats on channels the teammate may work on (see ChannelAccess). */
    public function scopeAccessibleBy(Builder $query, ?User $user): Builder
    {
        return $user ? app(ChannelAccess::class)->apply($query, $user) : $query;
    }

    public function isWebchat(): bool
    {
        return $this->channel === self::WEBCHAT;
    }

    /** WhatsApp has templates, forms, product cards, reactions and calls; the other channels don't. */
    public function isWhatsapp(): bool
    {
        return $this->channel === null || $this->channel === self::WHATSAPP;
    }

    public function hasWindow(): bool
    {
        return in_array($this->channel ?? self::WHATSAPP, self::WINDOW_CHANNELS, true);
    }

    public function aiChatbot(): BelongsTo
    {
        return $this->belongsTo(AiChatbot::class);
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

    /** True while the 24h customer-service window is open (free-form messages allowed). Some channels have no window. */
    public function isWindowOpen(): bool
    {
        return ! $this->hasWindow() || $this->window_expires_at !== null && $this->window_expires_at->isFuture();
    }

    /** open | expired | awaiting_reply (customer never wrote). */
    public function windowState(): string
    {
        if ($this->last_inbound_at === null && $this->hasWindow()) {
            return 'awaiting_reply';
        }

        return $this->isWindowOpen() ? 'open' : 'expired';
    }
}
