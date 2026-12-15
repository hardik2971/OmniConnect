<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * direction: inbound | outbound. status: pending | sent | delivered | read | failed | received.
 * sender_type: contact | user | bot | ai | campaign | system | api.
 */
class Message extends TenantModel
{
    protected $dateFormat = 'Y-m-d H:i:s.u';

    public const STATUS_RANK = ['pending' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'reactions' => 'array',
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
            'pinned_at' => 'datetime',
            'pin_expires_at' => 'datetime',
        ];
    }

    /** A chat's messages, without those from before it was deleted. */
    public function scopeVisibleIn(Builder $q, Conversation $c): void
    {
        $q->where('conversation_id', $c->id)->when($c->history_from, fn ($w) => $w->where('created_at', '>', $c->history_from->format('Y-m-d H:i:s.u')));
    }

    /** The time with microseconds: a date object in a where() loses them, and messages often share a second. */
    public function createdAtExact(): string
    {
        return $this->created_at->format('Y-m-d H:i:s.u');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function media(): BelongsTo
    {
        return $this->belongsTo(MediaUpload::class, 'media_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(MessageTemplate::class, 'template_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }
}
