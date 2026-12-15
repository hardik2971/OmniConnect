<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One text, picture or video for one or more Facebook Pages and Instagram accounts. */
class SocialPost extends TenantModel
{
    public const STATUSES = ['draft', 'scheduled', 'publishing', 'published', 'partly', 'failed'];

    protected function casts(): array
    {
        return ['targets' => 'array', 'scheduled_at' => 'datetime', 'published_at' => 'datetime'];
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
