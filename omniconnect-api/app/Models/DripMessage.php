<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One step of a drip. */
class DripMessage extends TenantModel
{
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

    public function drip(): BelongsTo
    {
        return $this->belongsTo(Drip::class)->withTrashed();
    }

    public function messageTemplate(): BelongsTo
    {
        return $this->belongsTo(MessageTemplate::class, 'message_template_id');
    }
}
