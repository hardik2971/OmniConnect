<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A merchant catalog product (Commerce → Products). */
class Product extends TenantModel
{
    protected function casts(): array
    {
        return ['price' => 'decimal:2'];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
