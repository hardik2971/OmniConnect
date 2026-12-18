<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One ordinary phone call held by a voice bot. WhatsApp calls are in Call. */
class PhoneCall extends TenantModel
{
    public const OPEN = ['calling', 'in_progress'];

    public const STATUSES = ['calling', 'in_progress', 'completed', 'voicemail', 'no_answer', 'busy', 'failed'];

    protected function casts(): array
    {
        return ['answered_at' => 'datetime', 'ended_at' => 'datetime', 'duration_seconds' => 'integer', 'silences' => 'integer', 'recording_seconds' => 'integer',
            'flow_state' => 'array', 'voicemail_seconds' => 'integer'];
    }

    /** A recording that can be played: Twilio finished it and nobody deleted it. */
    public function hasRecording(): bool
    {
        return $this->recording_status === 'completed' && (string) $this->recording_sid !== '';
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(PhoneLine::class, 'phone_line_id');
    }

    public function bot(): BelongsTo
    {
        return $this->belongsTo(VoiceBot::class, 'voice_bot_id');
    }

    /** The voice flow that answered the call. */
    public function flow(): BelongsTo
    {
        return $this->belongsTo(BotFlow::class, 'bot_flow_id');
    }

    public function hasVoicemail(): bool
    {
        return $this->voicemail_status === 'completed' && (string) $this->voicemail_sid !== '';
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(VoiceCampaign::class, 'voice_campaign_id');
    }

    public function campaignContact(): BelongsTo
    {
        return $this->belongsTo(VoiceCampaignContact::class, 'voice_campaign_contact_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function turns(): HasMany
    {
        return $this->hasMany(PhoneCallTurn::class)->orderBy('position');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** The number at the other end. */
    public function otherNumber(): string
    {
        return $this->direction === 'inbound' ? $this->from_number : $this->to_number;
    }
}
