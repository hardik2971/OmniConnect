<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/** A file, web page or sheet whose text the AI agents can answer from. */
class KnowledgeSource extends TenantModel
{
    public const DISK = 'local';

    protected $attributes = ['status' => 'pending', 'is_active' => true, 'chunks_count' => 0];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'indexed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::deleted(fn (self $s) => $s->path && Storage::disk(self::DISK)->delete($s->path));
    }

    public function chunks(): HasMany
    {
        return $this->hasMany(KnowledgeChunk::class)->orderBy('position');
    }
}
