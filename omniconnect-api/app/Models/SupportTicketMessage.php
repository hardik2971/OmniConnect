<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class SupportTicketMessage extends TenantModel
{
    protected $hidden = ['attachment_path'];

    /** Time-ordered ids keep messages written in the same second in order. */
    public function newUniqueId(): string
    {
        return (string) Str::uuid7();
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'support_ticket_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
