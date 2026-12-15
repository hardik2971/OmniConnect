<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VoiceCampaignContact extends TenantModel
{
    public const STATUSES = ['waiting', 'calling', 'answered', 'voicemail', 'no_answer', 'busy', 'failed', 'skipped'];

    protected function casts(): array
    {
        return ['next_attempt_at' => 'datetime', 'attempts' => 'integer'];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(VoiceCampaign::class, 'voice_campaign_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
