<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Deal extends TenantModel
{
    public const PRIORITIES = ['low', 'medium', 'high'];

    public const STATUSES = ['open', 'won', 'lost'];

    protected function casts(): array
    {
        return [
            'value' => 'decimal:2',
            'position' => 'integer',
            'expected_close_date' => 'date:Y-m-d',
            'stage_changed_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(Pipeline::class);
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(PipelineStage::class, 'stage_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }
}
