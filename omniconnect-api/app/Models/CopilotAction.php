<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A change the assistant suggested. Runs only when the person who asked presses Confirm. */
class CopilotAction extends TenantModel
{
    public const PROPOSED = 'proposed';

    public const RUNNING = 'running';

    public const CONFIRMED = 'confirmed';

    public const CANCELLED = 'cancelled';

    public const FAILED = 'failed';

    public const EXPIRED = 'expired';

    /** Minutes a suggestion can be confirmed for. Things change; after that the person asks again. */
    public const TTL_MINUTES = 30;

    protected function casts(): array
    {
        return ['params' => 'array', 'details' => 'array', 'expires_at' => 'datetime', 'decided_at' => 'datetime'];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(CopilotMessage::class, 'copilot_message_id');
    }

    /** The status as the person sees it: an unanswered suggestion past its time is expired. */
    public function currentStatus(): string
    {
        return $this->status === self::PROPOSED && $this->expires_at->isPast() ? self::EXPIRED : $this->status;
    }
}
