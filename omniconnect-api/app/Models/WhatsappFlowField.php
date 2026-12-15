<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One ordered content field (input or display text) inside a WhatsappFlowScreen. */
class WhatsappFlowField extends TenantModel
{
    public const TYPES = [
        'short-answer', 'paragraph', 'dropdown', 'single-choice', 'multi-choice', 'rating', 'large-heading', 'small-text', 'opt-in', 'date',
    ];

    /** Types that need a list of options. */
    public const CHOICE_TYPES = ['dropdown', 'single-choice', 'multi-choice'];

    /** Display-only types render text but collect no answer. */
    public const DISPLAY_TYPES = ['large-heading', 'small-text'];

    protected function casts(): array
    {
        return [
            'required' => 'boolean',
            'options' => 'array',
            'position' => 'integer',
        ];
    }

    public function screen(): BelongsTo
    {
        return $this->belongsTo(WhatsappFlowScreen::class, 'whatsapp_flow_screen_id');
    }
}
