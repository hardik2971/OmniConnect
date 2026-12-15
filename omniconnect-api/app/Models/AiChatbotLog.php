<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One customer message an AI agent dealt with, and how it went. */
class AiChatbotLog extends TenantModel
{
    public const STATUSES = ['replied', 'handed_off', 'limit_reached', 'no_knowledge', 'failed'];

    protected function casts(): array
    {
        return ['sources' => 'array'];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }
}
