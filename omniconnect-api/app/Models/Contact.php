<?php

namespace App\Models;

use App\Services\Connectors\Crm\CrmSyncService;
use App\Services\Connectors\HubspotSyncService;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Contact extends TenantModel
{
    public const LIFECYCLE_STAGES = ['lead', 'opportunity', 'customer'];

    protected function casts(): array
    {
        return [
            'attributes' => 'array',
            'allow_campaign' => 'boolean',
            // Unsubscribed from campaign mail only (the email unsubscribe link); other channels still send.
            'email_opted_out' => 'boolean',
            'email_opted_out_at' => 'datetime',
            'is_blocked' => 'boolean',
            'last_message_at' => 'datetime',
            'muted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saved(function (self $c) {
            CrmSyncService::contactSaved($c);
            HubspotSyncService::contactSaved($c);
        });
    }

    /** International number with a plus, or null for a website visitor. */
    public function plusNumber(bool $mask = false): ?string
    {
        return $this->wa_id ? ($mask ? Phone::mask('+'.$this->wa_id) : '+'.$this->wa_id) : null;
    }

    public function label(): string
    {
        return $this->name ?: ($this->plusNumber() ?? 'Website visitor');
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
        return $this->hasOne(Conversation::class)->where('channel', Conversation::WHATSAPP);
    }

    public function segments(): BelongsToMany
    {
        return $this->belongsToMany(Segment::class, 'segment_contacts')->withPivot('excluded')->withTimestamps();
    }

    public function notes(): HasMany
    {
        return $this->hasMany(ContactNote::class);
    }

    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class);
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }
}
