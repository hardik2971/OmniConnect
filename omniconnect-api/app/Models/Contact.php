<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Contact extends TenantModel
{
    protected function casts(): array
    {
        return [
            'attributes' => 'array',
            'allow_campaign' => 'boolean',
            'is_blocked' => 'boolean',
            'last_message_at' => 'datetime',
        ];
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'contact_tag');
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function conversation(): HasOne
    {
        return $this->hasOne(Conversation::class)->where('channel', 'whatsapp');
    }

    public function segments(): BelongsToMany
    {
        return $this->belongsToMany(Segment::class, 'segment_contacts')->withPivot('excluded')->withTimestamps();
    }
}
