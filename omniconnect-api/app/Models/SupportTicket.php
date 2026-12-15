<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupportTicket extends TenantModel
{
    public const CATEGORIES = ['general', 'billing', 'technical', 'feature_request', 'account'];

    public const PRIORITIES = ['low', 'medium', 'high'];

    public const STATUSES = ['open', 'pending', 'resolved', 'closed'];

    protected function casts(): array
    {
        return ['last_reply_at' => 'datetime', 'resolved_at' => 'datetime', 'closed_at' => 'datetime', 'number' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(SupportTicketMessage::class)->orderBy('created_at')->orderBy('id');
    }
}
