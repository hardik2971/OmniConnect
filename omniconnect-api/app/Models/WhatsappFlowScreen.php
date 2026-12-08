<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One ordered screen of a WhatsappFlow. */
class WhatsappFlowScreen extends TenantModel
{
    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    public function flow(): BelongsTo
    {
        return $this->belongsTo(WhatsappFlow::class, 'whatsapp_flow_id');
    }

    public function fields(): HasMany
    {
        return $this->hasMany(WhatsappFlowField::class, 'whatsapp_flow_screen_id')->orderBy('position');
    }
}
