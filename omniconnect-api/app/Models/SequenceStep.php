<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SequenceStep extends TenantModel
{
    public const TYPES = ['text', 'template', 'image', 'video', 'sticker'];
    public const MEDIA_TYPES = ['image', 'video', 'sticker'];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'template_variables' => 'array',
            'days_of_week' => 'array',
            'sort_order' => 'integer',
            'delay_value' => 'integer',
        ];
    }

    public function sequence(): BelongsTo
    {
        return $this->belongsTo(Sequence::class)->withTrashed();
    }

    public function messageTemplate(): BelongsTo
    {
        return $this->belongsTo(MessageTemplate::class, 'message_template_id');
    }
}
