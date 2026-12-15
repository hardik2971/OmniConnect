<?php

namespace App\Jobs\Phone;

use App\Exceptions\WhatsAppException;
use App\Models\PhoneCall;
use App\Models\VoiceCampaignContact;
use App\Services\Campaigns\AudienceResolver;
use App\Services\Phone\PhoneLineService;
use App\Services\Phone\VoiceCampaignService;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class PlaceCampaignCall implements ShouldQueue
{
    use Queueable;

    /** Never repeated by the queue: a second run could ring the same person twice. */
    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public string $businessId, public string $personId) {}

    public function handle(PhoneLineService $lines, VoiceCampaignService $campaigns): void
    {
        Tenant::run($this->businessId, function () use ($lines, $campaigns) {
            $person = VoiceCampaignContact::with(['campaign.bot', 'campaign.line', 'contact'])->find($this->personId);
            $c = $person?->campaign;
            if (! $c || $person->status !== 'calling') {
                return;
            }
            // The campaign was paused, or the queue ran late and it's past the calling hours.
            if ($c->status !== 'running' || ! $campaigns->isCallingTime($c) || ! $c->bot || ! $c->line) {
                $person->update(['status' => 'waiting', 'attempts' => max(0, $person->attempts - 1)]);

                return;
            }
            $number = AudienceResolver::normalizeNumber($person->contact?->wa_id);
            if (! $number || ! $person->contact->allow_campaign || $person->contact->is_blocked) {
                $person->update(['status' => 'skipped', 'error' => 'This contact no longer accepts campaigns.']);

                return;
            }
            $call = PhoneCall::create(['phone_line_id' => $c->phone_line_id, 'voice_bot_id' => $c->voice_bot_id, 'voice_campaign_id' => $c->id,
                'voice_campaign_contact_id' => $person->id, 'contact_id' => $person->contact_id, 'direction' => 'outbound', 'from_number' => $c->line->number, 'to_number' => '+'.$number]);
            try {
                $lines->dial($c->line, $call, $c->bot->max_minutes, true, (bool) $c->voicemail_text);
            } catch (WhatsAppException) {
                $campaigns->refused($person, $call->refresh());
            }
        });
    }
}
