<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One customer's answers to a WhatsApp form. */
class WhatsappFlowSubmission extends TenantModel
{
    protected function casts(): array
    {
        return ['answers' => 'array', 'is_test' => 'boolean', 'submitted_at' => 'datetime'];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
