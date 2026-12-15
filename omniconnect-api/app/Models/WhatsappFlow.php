<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A WhatsApp Flow (Meta in-chat form). Statuses: draft | published | deprecated (deprecated is set only by the
 * Meta sync). `meta_flow_id` + `meta_entry_screen_id` are what senders (bot engine, checkout) need.
 */
class WhatsappFlow extends TenantModel
{
    public const DRAFT = 'draft';

    public const PUBLISHED = 'published';

    public const DEPRECATED = 'deprecated';

    protected function casts(): array
    {
        return [
            'categories' => 'array',
            'flow_json' => 'array',
            'meta_published_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(WhatsappFlowSubmission::class, 'whatsapp_flow_id');
    }

    public function screens(): HasMany
    {
        return $this->hasMany(WhatsappFlowScreen::class, 'whatsapp_flow_id')->orderBy('position');
    }
}
