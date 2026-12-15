<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class KnowledgeBase extends TenantModel
{
    public function categories(): HasMany
    {
        return $this->hasMany(KnowledgeBaseCategory::class)->orderBy('created_at');
    }

    public function sources(): HasMany
    {
        return $this->hasMany(KnowledgeSource::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(KnowledgeBaseEntry::class);
    }
}
