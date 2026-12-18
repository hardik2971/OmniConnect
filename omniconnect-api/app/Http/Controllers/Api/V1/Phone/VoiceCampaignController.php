<?php

namespace App\Http\Controllers\Api\V1\Phone;

use App\Http\Controllers\Controller;
use App\Models\PhoneLine;
use App\Models\VoiceBot;
use App\Models\VoiceCampaign;
use App\Models\VoiceCampaignContact;
use App\Services\Campaigns\AudienceResolver;
use App\Services\Campaigns\CampaignService;
use App\Services\Inbox\ConversationService;
use App\Services\Phone\VoiceCampaignService;
use App\Support\ApiResponse;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** /phone/campaigns — a voice bot calls many contacts. */
class VoiceCampaignController extends Controller
{
    private const WITH = ['bot:id,name', 'line:id,number', 'creator:id,name'];

    public function __construct(private VoiceCampaignService $campaigns) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['nullable', Rule::in(VoiceCampaign::STATUSES)], 'search' => 'nullable|string|max:100', 'per_page' => 'nullable|integer|between:1,50']);
        $q = VoiceCampaign::with(self::WITH)->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($f['search'] ?? null, fn ($q, $s) => $q->where('name', 'like', '%'.addcslashes($s, '%_\\').'%'));

        return ApiResponse::paginated($q->latest()->orderByDesc('id')->paginate((int) ($f['per_page'] ?? 20)), 'OK', fn ($c) => $this->campaigns->format($c));
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success($this->campaigns->format(VoiceCampaign::with(self::WITH)->findOrFail($id)));
    }

    public function people(Request $request, string $id): JsonResponse
    {
        $f = $request->validate(['status' => ['nullable', Rule::in(VoiceCampaignContact::STATUSES)], 'per_page' => 'nullable|integer|between:1,100']);
        $mask = app(ConversationService::class)->shouldMaskPhones($request->user());
        $q = VoiceCampaign::findOrFail($id)->people()->with('contact:id,name,wa_id')->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))->orderByDesc('updated_at')->orderBy('id');

        return ApiResponse::paginated($q->paginate((int) ($f['per_page'] ?? 20)), 'OK', fn ($p) => ['id' => $p->id, 'status' => $p->status, 'attempts' => $p->attempts, 'error' => $p->error,
            'next_attempt_at' => $p->next_attempt_at?->toIso8601String(), 'contact' => $p->contact ? ['id' => $p->contact->id, 'name' => $p->contact->name,
                'phone' => $mask ? Phone::mask('+'.$p->contact->wa_id) : '+'.$p->contact->wa_id] : null]);
    }

    public function store(Request $request, AudienceResolver $audience): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:100', 'voice_bot_id' => 'required|uuid', 'phone_line_id' => 'required|uuid',
            'opening' => ['required', 'string', 'max:500', VoiceBotController::spokenText()], 'goal' => 'nullable|string|max:2000',
            'voicemail_text' => ['nullable', 'string', 'max:500', VoiceBotController::spokenText()], 'scheduled_at' => 'nullable|date|after:now',
            'calls_per_minute' => 'integer|between:1,30', 'max_attempts' => 'integer|between:1,3', 'retry_minutes' => 'integer|between:15,1440',
            // Calls outside these hours are against the rules in many countries.
            'call_from' => ['required', 'date_format:H:i', 'after_or_equal:08:00'], 'call_to' => ['required', 'date_format:H:i', 'after:call_from', 'before_or_equal:21:00'],
            'call_days' => 'required|array|min:1', 'call_days.*' => 'integer|between:1,7|distinct', 'consent' => 'accepted',
        ] + CampaignService::audienceRules(), [
            'consent.accepted' => 'Confirm that these people agreed to be called.', 'call_from.after_or_equal' => 'Calls can start at 08:00 at the earliest.',
            'call_to.before_or_equal' => 'Calls must end by 21:00.', 'call_to.after' => 'The end must be later than the start.', 'call_days.required' => 'Choose at least one day.',
        ]);
        $bot = VoiceBot::findOrFail($data['voice_bot_id']);
        if (! $bot->is_active) {
            throw ValidationException::withMessages(['voice_bot_id' => 'This voice bot is switched off.']);
        }
        $line = PhoneLine::where('status', PhoneLine::CONNECTED)->findOrFail($data['phone_line_id']);
        if ($line->isExotel()) {
            throw ValidationException::withMessages(['phone_line_id' => PhoneLine::EXOTEL_ONLY_CALLS]);
        }
        $spec = array_intersect_key($data, array_flip(['audience_type', 'segment_id', 'contact_ids', 'tag_ids']));
        if (! $audience->eligibleContactIds($spec)) {
            throw ValidationException::withMessages(['audience_type' => 'There is nobody to call: no contact in this audience accepts campaigns.']);
        }
        $c = VoiceCampaign::create(['voice_bot_id' => $bot->id, 'phone_line_id' => $line->id, 'audience' => $spec, 'status' => 'scheduled', 'consent_confirmed_at' => now(),
            'call_days' => array_map('intval', $data['call_days']), 'created_by' => $request->user()->id]
            + array_intersect_key($data, array_flip(['name', 'opening', 'goal', 'voicemail_text', 'scheduled_at', 'calls_per_minute', 'max_attempts', 'retry_minutes', 'call_from', 'call_to'])));

        return ApiResponse::created($this->campaigns->format($c->fresh(self::WITH)), 'Voice campaign saved');
    }

    public function pause(string $id): JsonResponse
    {
        return $this->move($id, ['running', 'scheduled'], fn ($c) => ['status' => 'paused', 'last_error' => null], 'Paused. Calls that are already ringing go on.');
    }

    public function resume(string $id): JsonResponse
    {
        return $this->move($id, ['paused'], fn ($c) => ['status' => $c->started_at ? 'running' : 'scheduled', 'last_error' => null], 'The campaign goes on');
    }

    public function cancel(string $id): JsonResponse
    {
        return $this->move($id, ['running', 'scheduled', 'paused'], fn ($c) => ['status' => 'cancelled', 'finished_at' => now()], 'Cancelled');
    }

    public function destroy(string $id): JsonResponse
    {
        $c = VoiceCampaign::findOrFail($id);
        if ($c->status === 'running') {
            return ApiResponse::error('Cancel this campaign before you delete it.', 409);
        }
        $c->delete();

        return ApiResponse::success(null, 'Deleted. The calls stay in the call list.');
    }

    private function move(string $id, array $from, callable $to, string $message): JsonResponse
    {
        $c = VoiceCampaign::findOrFail($id);
        if (! VoiceCampaign::whereKey($c->id)->whereIn('status', $from)->update($to($c) + ['updated_at' => now()])) {
            return ApiResponse::error('This campaign is '.$c->fresh()->status.'.', 409);
        }

        return ApiResponse::success($this->campaigns->format($c->fresh(self::WITH)), $message);
    }
}
