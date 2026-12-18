<?php

namespace App\Services\Phone;

use App\Jobs\Phone\PlaceCampaignCall;
use App\Models\Business;
use App\Models\PhoneCall;
use App\Models\PhoneLine;
use App\Models\VoiceCampaign;
use App\Models\VoiceCampaignContact;
use App\Services\Campaigns\AudienceResolver;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Runs voice campaigns a few calls at a time. Called once a minute per campaign, in its own workspace. */
class VoiceCampaignService
{
    /** A call that Twilio never reported on is given up after this long. */
    private const LOST_AFTER_MINUTES = 45;

    private const FAILURES_IN_A_ROW = 5;

    public function __construct(private AudienceResolver $audience) {}

    public function tick(VoiceCampaign $c): void
    {
        if ($c->status === 'scheduled') {
            if ($c->scheduled_at && $c->scheduled_at->isFuture() || ! $this->begin($c)) {
                return;
            }
        }
        $this->giveUpLostCalls($c);
        if (! $this->canRun($c)) {
            return;
        }
        if ($this->isCallingTime($c)) {
            $due = $c->people()->where('status', 'waiting')->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
                ->orderBy('attempts')->orderBy('created_at')->orderBy('id')->limit($c->calls_per_minute)->pluck('id');
            foreach ($due as $i => $id) {
                if (VoiceCampaignContact::whereKey($id)->where('status', 'waiting')->update(['status' => 'calling', 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()])) {
                    PlaceCampaignCall::dispatch($c->business_id, $id)->delay(now()->addSeconds(intdiv($i * 60, $c->calls_per_minute)));
                }
            }
        }
        $this->finishIfDone($c);
    }

    /** Fixes the list of people at the moment the campaign starts. */
    private function begin(VoiceCampaign $c): bool
    {
        // Only one run may start it.
        if (! VoiceCampaign::whereKey($c->id)->where('status', 'scheduled')->update(['status' => 'running', 'started_at' => now(), 'last_error' => null])) {
            return false;
        }
        $c->refresh();
        $ids = $this->audience->eligibleContactIds($c->audience);
        foreach (array_chunk($ids, 500) as $chunk) {
            VoiceCampaignContact::insertOrIgnore(array_map(fn ($id) => ['id' => (string) Str::uuid7(), 'business_id' => $c->business_id, 'voice_campaign_id' => $c->id,
                'contact_id' => $id, 'status' => 'waiting', 'attempts' => 0, 'created_at' => now(), 'updated_at' => now()], $chunk));
        }
        if (! $ids) {
            $c->update(['status' => 'finished', 'finished_at' => now(), 'last_error' => 'There was nobody to call: no contact in this audience accepts campaigns.']);
        }

        return (bool) $ids;
    }

    private function canRun(VoiceCampaign $c): bool
    {
        $problem = match (true) {
            $c->line?->status !== 'connected' => 'The phone number is not connected.',
            (bool) $c->line?->isExotel() => PhoneLine::EXOTEL_ONLY_CALLS,
            ! $c->bot?->is_active => 'The voice bot is switched off or deleted.',
            ! app(PhoneAgent::class)->isAllowed($c->business_id) => 'AI answers are not available: the plan\'s monthly AI replies are used up or the AI service is not set up.',
            default => null,
        };
        if ($problem) {
            $this->pause($c, $problem);
        }

        return $problem === null;
    }

    public function pause(VoiceCampaign $c, ?string $why = null): void
    {
        VoiceCampaign::whereKey($c->id)->whereIn('status', ['running', 'scheduled'])->update(['status' => 'paused', 'last_error' => $why]);
    }

    public function isCallingTime(VoiceCampaign $c): bool
    {
        $now = now($this->timezone());
        $time = $now->format('H:i');

        return in_array($now->isoWeekday(), $c->call_days, true) && $time >= $c->call_from && $time < $c->call_to;
    }

    public function timezone(): string
    {
        return Business::find(Tenant::idOrFail())?->timezone ?: 'UTC';
    }

    /** One call of a campaign is over. */
    public function called(PhoneCall $call): void
    {
        $person = $call->campaignContact;
        $c = $call->campaign;
        if (! $person || ! $c || $person->status !== 'calling') {
            return;
        }
        $result = $call->status === 'completed' ? 'answered' : $call->status;
        $again = in_array($result, ['no_answer', 'busy'], true) && $person->attempts < $c->max_attempts;
        $person->update(['status' => $again ? 'waiting' : $result, 'next_attempt_at' => $again ? now()->addMinutes($c->retry_minutes) : null, 'error' => $call->error]);
        $this->finishIfDone($c);
    }

    /** Twilio refused a call. When it refuses everything (keys changed, no credit), the campaign waits for a person. */
    public function refused(VoiceCampaignContact $person, PhoneCall $call): void
    {
        $person->update(['status' => 'failed', 'error' => $call->error]);
        $last = PhoneCall::where('voice_campaign_id', $person->voice_campaign_id)->latest('created_at')->orderByDesc('id')->limit(self::FAILURES_IN_A_ROW)->get(['status', 'external_id']);
        if ($last->count() === self::FAILURES_IN_A_ROW && $last->every(fn ($x) => $x->status === 'failed' && ! $x->external_id)) {
            $this->pause($person->campaign, mb_substr('Twilio refused several calls in a row: '.$call->error, 0, 500));
        }
        $this->finishIfDone($person->campaign);
    }

    private function giveUpLostCalls(VoiceCampaign $c): void
    {
        $lost = $c->people()->where('status', 'calling')->where('updated_at', '<', now()->subMinutes(self::LOST_AFTER_MINUTES))->pluck('id');
        if ($lost->isEmpty()) {
            return;
        }
        PhoneCall::whereIn('voice_campaign_contact_id', $lost)->whereNull('ended_at')->update(['status' => 'failed', 'ended_at' => now(), 'error' => 'Twilio did not report how this call ended.']);
        VoiceCampaignContact::whereIn('id', $lost)->where('status', 'calling')->update(['status' => 'failed', 'error' => 'Twilio did not report how this call ended.']);
    }

    private function finishIfDone(VoiceCampaign $c): void
    {
        if (! $c->people()->whereIn('status', ['waiting', 'calling'])->exists()) {
            VoiceCampaign::whereKey($c->id)->where('status', 'running')->update(['status' => 'finished', 'finished_at' => now()]);
        }
    }

    public function format(VoiceCampaign $c): array
    {
        $counts = array_merge(array_fill_keys(VoiceCampaignContact::STATUSES, 0), $c->people()->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all());

        return ['id' => $c->id, 'name' => $c->name, 'status' => $c->status, 'last_error' => $c->last_error,
            'voice_bot_id' => $c->voice_bot_id, 'voice_bot_name' => $c->bot?->name, 'phone_line_id' => $c->phone_line_id, 'phone_number' => $c->line?->number,
            'opening' => $c->opening, 'goal' => $c->goal, 'audience' => $c->audience, 'voicemail_text' => $c->voicemail_text,
            'calls_per_minute' => $c->calls_per_minute, 'call_from' => $c->call_from, 'call_to' => $c->call_to, 'call_days' => $c->call_days, 'timezone' => $this->timezone(),
            'max_attempts' => $c->max_attempts, 'retry_minutes' => $c->retry_minutes, 'people_count' => array_sum($counts), 'results' => $counts,
            'scheduled_at' => $c->scheduled_at?->toIso8601String(), 'started_at' => $c->started_at?->toIso8601String(), 'finished_at' => $c->finished_at?->toIso8601String(),
            'created_by' => $c->creator?->name, 'created_at' => $c->created_at?->toIso8601String()];
    }
}
