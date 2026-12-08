<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The bot flow currently walking a conversation (one row per conversation, reused on restart). */
class ConversationBotSession extends TenantModel
{
    public const ACTIVE = 'active';

    /** Paused on a Time Delay or Collect Payment node. */
    public const WAITING = 'waiting';

    public const COMPLETED = 'completed';

    public const HANDED_OFF = 'handed_off';

    public const EXPIRED = 'expired';

    public const ERROR = 'error';

    protected function casts(): array
    {
        return [
            'variables' => 'array',
            'resume_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'handed_off_at' => 'datetime',
            'last_user_message_at' => 'datetime',
            'step_count' => 'integer',
            'fallback_count' => 'integer',
            'exit_notice_sent' => 'boolean',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function flow(): BelongsTo
    {
        return $this->belongsTo(BotFlow::class, 'flow_id');
    }

    public function currentNode(): BelongsTo
    {
        return $this->belongsTo(BotNode::class, 'current_node_id');
    }

    public function isLive(): bool
    {
        return in_array($this->status, [self::ACTIVE, self::WAITING], true);
    }
}
