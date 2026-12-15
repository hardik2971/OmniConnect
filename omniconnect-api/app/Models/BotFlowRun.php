<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One run of a chatbot in one chat (the history behind the run counts). */
class BotFlowRun extends TenantModel
{
    public const RUNNING = 'running';

    /** Another chatbot, or a restart, took over before this run finished. */
    public const REPLACED = 'replaced';

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'ended_at' => 'datetime', 'step_count' => 'integer'];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }
}
