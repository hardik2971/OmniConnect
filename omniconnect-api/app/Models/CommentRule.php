<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Comment to DM: what to do when someone comments on a Facebook Page or Instagram post. */
class CommentRule extends TenantModel
{
    public const CHANNELS = ['facebook', 'instagram', 'both'];

    public const TRIGGERS = ['any', 'keywords', 'ai_intent'];

    public const FOLLOW_UPS = ['none', 'flow', 'ai_agent'];

    protected $attributes = ['is_active' => true, 'post_scope' => 'all', 'match_type' => 'contains', 'follow_up' => 'none', 'once_per_post' => true, 'cooldown_minutes' => 0];

    protected function casts(): array
    {
        return [
            'posts' => 'array', 'keywords' => 'array', 'public_replies' => 'array',
            'like_comment' => 'boolean', 'public_reply' => 'boolean', 'send_dm' => 'boolean', 'once_per_post' => 'boolean', 'is_active' => 'boolean',
            'cooldown_minutes' => 'integer', 'reply_index' => 'integer', 'hits' => 'integer', 'replies_sent' => 'integer', 'replies_failed' => 'integer',
            'dms_sent' => 'integer', 'dms_failed' => 'integer', 'last_triggered_at' => 'datetime',
        ];
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(ChannelConnection::class, 'channel_connection_id');
    }

    /** Whether this rule listens on a Facebook Page (messenger) or Instagram connection. */
    public function covers(ChannelConnection $c): bool
    {
        $platform = $c->type === Conversation::INSTAGRAM ? 'instagram' : 'facebook';

        return ($this->channel === 'both' || $this->channel === $platform)
            && (! $this->channel_connection_id || $this->channel_connection_id === $c->id);
    }
}
