<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KnowledgeChunk extends TenantModel
{
    public function source(): BelongsTo
    {
        return $this->belongsTo(KnowledgeSource::class, 'knowledge_source_id');
    }
}
