<?php

namespace App\Models;

class KnowledgeBase extends TenantModel
{
    public function categories(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(KnowledgeBaseCategory::class)->orderBy('created_at');
    }

    public function entries(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(KnowledgeBaseEntry::class);
    }
}
