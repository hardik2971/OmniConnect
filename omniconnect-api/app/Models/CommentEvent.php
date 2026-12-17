<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One comment seen by Comment to DM and what was done with it. Kept for 90 days. */
class CommentEvent extends TenantModel
{
    use MassPrunable;

    public const DONE = 'done';

    public const PARTIAL = 'partial';

    public const FAILED = 'failed';

    public const NO_MATCH = 'no_match';

    public const SKIPPED = 'skipped';

    protected function casts(): array
    {
        return ['actions' => 'array'];
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(CommentRule::class, 'comment_rule_id');
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(ChannelConnection::class, 'channel_connection_id');
    }

    public function prunable(): Builder
    {
        return static::withoutGlobalScopes()->where('created_at', '<', now()->subDays(90));
    }
}
