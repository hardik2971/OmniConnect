<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A new Meta ad that is not finished yet. Only kept here: nothing is sent to Meta until it is created. */
class MetaAdDraft extends TenantModel
{
    protected function casts(): array
    {
        return ['data' => 'array'];
    }

    public function media(): BelongsTo
    {
        return $this->belongsTo(MediaUpload::class, 'media_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
