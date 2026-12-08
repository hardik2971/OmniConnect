<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SequenceRecipientStep extends TenantModel
{
    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'sent_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(SequenceRecipient::class, 'sequence_recipient_id');
    }

    public function step(): BelongsTo
    {
        return $this->belongsTo(SequenceStep::class, 'sequence_step_id');
    }
}
