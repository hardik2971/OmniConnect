<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** One ordinary phone call held by a voice bot. WhatsApp calls are in Call. */
class PhoneCall extends TenantModel
{
    public const OPEN = ['calling', 'in_progress'];

    public const STATUSES = ['calling', 'in_progress', 'completed', 'voicemail', 'no_answer', 'busy', 'failed'];

    protected function casts(): array
    {
        return ['answered_at' => 'datetime', 'ended_at' => 'datetime', 'duration_seconds' => 'integer', 'silences' => 'integer', 'recording_seconds' => 'integer',
            'flow_state' => 'array', 'voicemail_seconds' => 'integer', 'recording_url' => 'encrypted'];
    }

    /** Exotel's address of the recording: only the server fetches it. */
    protected $hidden = ['recording_url'];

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

    /** Who started a test call or a click-to-call. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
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

    /**
     * Call minutes this month per number and direction, counted like Twilio bills them: every call rounded up to the
     * full minute. The ONE place minutes are counted: the plan limit (EntitlementService) and the calls page both use it.
     * Summed in SQL; no tenant scope (the plan check runs with a business id only).
     *
     * @return Collection<int, object{phone_line_id: ?string, direction: string, minutes: int, calls: int}>
     */
    public static function monthUsage(string $businessId): Collection
    {
        $query = DB::table('phone_calls');
        // Integer division: MySQL's "/" gives decimals, the other databases divide integers as integers.
        $div = in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true) ? 'DIV' : '/';

        return $query->where('business_id', $businessId)->where('created_at', '>=', now()->startOfMonth())->where('duration_seconds', '>', 0)
            ->selectRaw("phone_line_id, direction, SUM((duration_seconds + 59) {$div} 60) as minutes, COUNT(*) as calls")
            ->groupBy('phone_line_id', 'direction')->get()
            ->map(fn ($r) => (object) ['phone_line_id' => $r->phone_line_id, 'direction' => (string) $r->direction, 'minutes' => (int) $r->minutes, 'calls' => (int) $r->calls]);
    }

    /** Call minutes this month in all (see monthUsage). */
    public static function monthMinutes(string $businessId): int
    {
        return (int) self::monthUsage($businessId)->sum('minutes');
    }
}
