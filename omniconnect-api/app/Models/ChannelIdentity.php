<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The same customer as a contact here and as a user id on an outside channel. */
class ChannelIdentity extends TenantModel
{
    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime'];
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(ChannelConnection::class, 'channel_connection_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
