<?php

namespace App\Http\Controllers\Api\V1\Phone;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\PhoneCall;
use App\Models\PhoneLine;
use App\Models\VoiceBot;
use App\Services\Analytics\AnalyticsSupport;
use App\Services\Inbox\ChannelAccess;
use App\Services\Inbox\ConversationService;
use App\Services\Phone\ExotelLineService;
use App\Services\Phone\PhoneAgent;
use App\Services\Phone\PhoneCallControlService;
use App\Services\Phone\PhoneLineService;
use App\Support\ApiResponse;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** /phone/calls — ordinary phone calls held by voice bots. */
class PhoneCallController extends Controller
{
    private const WITH = ['contact:id,name', 'bot:id,name', 'campaign:id,name', 'line:id,name,number,provider', 'flow:id,name', 'user:id,name'];

    public function index(Request $request): JsonResponse
    {
        [$q, $f] = $this->filtered($request);
        $mask = app(ConversationService::class)->shouldMaskPhones($request->user());

        return ApiResponse::paginated($q->paginate((int) ($f['per_page'] ?? 20)), 'OK', fn ($c) => $this->format($c, $mask));
    }

    /** The list as a CSV file, with the same filters; at most 10,000 calls. */
    public function export(Request $request): Response
    {
        [$q] = $this->filtered($request);
        $mask = app(ConversationService::class)->shouldMaskPhones($request->user());
        $rows = $q->limit(10000)->get()->map(fn (PhoneCall $c) => ($row = $this->format($c, $mask)) + [
            'contact_name' => $row['contact']['name'] ?? null, 'voice_bot_name' => $row['voice_bot']['name'] ?? null, 'campaign_name' => $row['campaign']['name'] ?? null,
            'line_number' => $row['line']['number'] ?? null, 'is_test' => $row['is_test'] ? 'yes' : 'no',
        ]);
        $headers = array_map(fn ($k, $v) => ['key' => $k, 'label' => $v],
            ['contact_name', 'number', 'direction', 'status', 'voice_bot_name', 'campaign_name', 'line_number', 'duration_seconds', 'created_at', 'answered_at', 'ended_at', 'end_reason', 'error', 'is_test'],
            ['Contact', 'Phone', 'Direction', 'Status', 'Voice bot', 'Voice campaign', 'Your number', 'Duration (seconds)', 'Started', 'Answered', 'Ended', 'End reason', 'Error', 'Test call']);

        return response(AnalyticsSupport::toCsv($headers, $rows), 200, [
            'Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="phone-calls.csv"',
        ]);
    }

    /** @return array{0: Builder, 1: array} */
    private function filtered(Request $request): array
    {
        $f = $request->validate(['direction' => 'nullable|in:inbound,outbound', 'status' => ['nullable', Rule::in(PhoneCall::STATUSES)], 'voice_bot_id' => 'nullable|uuid',
            'voice_campaign_id' => 'nullable|uuid', 'search' => 'nullable|string|max:100', 'per_page' => 'nullable|integer|between:1,100']);
        $q = PhoneCall::with(self::WITH);
        foreach (['direction', 'status', 'voice_bot_id', 'voice_campaign_id'] as $k) {
            $q->when($f[$k] ?? null, fn ($q, $v) => $q->where($k, $v));
        }
        if (! empty($f['search'])) {
            $term = '%'.addcslashes(trim($f['search']), '%_\\').'%';
            $digits = Phone::digits($f['search']);
            $q->where(fn ($w) => $w->whereHas('contact', fn ($c) => $c->where('name', 'like', $term))
                ->when($digits !== '', fn ($w) => $w->orWhere('from_number', 'like', "%$digits%")->orWhere('to_number', 'like', "%$digits%")));
        }

        return [$q->latest()->orderByDesc('id'), $f];
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $c = PhoneCall::with([...self::WITH, 'turns'])->findOrFail($id);

        return ApiResponse::success($this->format($c, app(ConversationService::class)->shouldMaskPhones($request->user()))
            + ['transcript' => $c->turns->map(fn ($t) => ['speaker' => $t->speaker, 'text' => $t->text, 'at' => $t->created_at?->toIso8601String()])->all()]
            + $this->flowPath($c));
    }

    /** Calls going on right now in the whole workspace, oldest first. */
    public function live(Request $request): JsonResponse
    {
        $mask = app(ConversationService::class)->shouldMaskPhones($request->user());
        $calls = PhoneCall::with(self::WITH)->whereIn('status', PhoneCall::OPEN)
            ->where('created_at', '>=', now()->subHours(PhoneCallControlService::LIVE_HOURS))->orderBy('created_at')->limit(200)->get();

        return ApiResponse::success($calls->map(fn ($c) => $this->format($c, $mask))->all());
    }

    /** Call minutes this month, in all and per number. */
    public function usage(PhoneCallControlService $control): JsonResponse
    {
        return ApiResponse::success($control->usage());
    }

    /** Hangs up a call that is going on. */
    public function end(Request $request, string $id, PhoneCallControlService $control): JsonResponse
    {
        $call = PhoneCall::findOrFail($id);
        $control->end($call);

        return ApiResponse::success($this->format($call->fresh(self::WITH), app(ConversationService::class)->shouldMaskPhones($request->user())), 'Ending the call');
    }

    /** Plays (or with ?download=1 downloads) the recording, passed on from Twilio. */
    public function recording(Request $request, string $id, PhoneCallControlService $control): StreamedResponse
    {
        return $control->recording(PhoneCall::findOrFail($id), $request->boolean('download'));
    }

    /** Plays (or downloads) the voicemail the caller left in a voice flow. */
    public function voicemail(Request $request, string $id, PhoneCallControlService $control): StreamedResponse
    {
        return $control->recording(PhoneCall::findOrFail($id), $request->boolean('download'), true);
    }

    public function deleteVoicemail(string $id, PhoneCallControlService $control): JsonResponse
    {
        $control->deleteRecording(PhoneCall::findOrFail($id), true);

        return ApiResponse::success(null, 'Voicemail deleted');
    }

    public function deleteRecording(string $id, PhoneCallControlService $control): JsonResponse
    {
        $control->deleteRecording(PhoneCall::findOrFail($id));

        return ApiResponse::success(null, 'Recording deleted');
    }

    /**
     * Click-to-call through an Exotel number: Exotel rings the teammate's own phone (their profile number), then the
     * customer. From a chat, only teammates who may open that chat can call from it.
     */
    public function connect(Request $request, ExotelLineService $exotel): JsonResponse
    {
        $data = $request->validate([
            'phone_line_id' => 'required|uuid', 'contact_id' => 'nullable|uuid', 'conversation_id' => 'nullable|uuid',
            'to' => ['required_without_all:contact_id,conversation_id', 'nullable', 'string', 'regex:/^\+?[0-9 ()\-]{8,24}$/'],
        ], ['to.regex' => 'Write the number with its country code, like +919812345678.', 'to.required_without_all' => 'Choose a contact or write a number to call.']);
        $line = PhoneLine::where('status', PhoneLine::CONNECTED)->findOrFail($data['phone_line_id']);
        if (! $line->isExotel()) {
            return ApiResponse::error('Calling your own phone first works with Exotel numbers. Twilio numbers call through voice bots.', 422);
        }
        $contact = null;
        if (! empty($data['conversation_id'])) {
            $conversation = app(ChannelAccess::class)->ensure($request->user(), Conversation::findOrFail($data['conversation_id']));
            $contact = Contact::findOrFail($conversation->contact_id);
        } elseif (! empty($data['contact_id'])) {
            $contact = Contact::findOrFail($data['contact_id']);
        }
        $to = $contact ? ExotelLineService::e164('+'.$contact->wa_id) : ExotelLineService::e164((string) $data['to']);
        if (! $to) {
            throw ValidationException::withMessages(['to' => 'This contact has no phone number that can be called.']);
        }
        $contact ??= Contact::where('wa_id', Phone::digits($to))->first();
        if ($contact?->is_blocked) {
            return ApiResponse::error('This contact is blocked.', 422);
        }
        $call = $exotel->clickToCall($line, $request->user(), $to, $contact);

        return ApiResponse::created($this->format($call->fresh(self::WITH), app(ConversationService::class)->shouldMaskPhones($request->user())),
            'Calling your phone. Pick up and Exotel connects you to the customer.');
    }

    /** Lets a bot call one number, to try it out. */
    public function store(Request $request, PhoneLineService $lines, PhoneAgent $agent): JsonResponse
    {
        $data = $request->validate(['phone_line_id' => 'required|uuid', 'voice_bot_id' => 'required|uuid', 'to' => ['required', 'string', 'regex:/^\+[0-9 ()\-]{8,24}$/']],
            ['to.regex' => 'Write the number with its country code, like +14155550123.']);
        $line = PhoneLine::where('status', PhoneLine::CONNECTED)->findOrFail($data['phone_line_id']);
        if ($line->isExotel()) {
            return ApiResponse::error(PhoneLine::EXOTEL_ONLY_CALLS, 422);
        }
        $bot = VoiceBot::findOrFail($data['voice_bot_id']);
        if (! $agent->isAllowed($bot->business_id)) {
            return ApiResponse::error('AI answers are not available: the plan\'s monthly AI replies are used up or the AI service is not set up.', 409);
        }
        $call = PhoneCall::create(['phone_line_id' => $line->id, 'voice_bot_id' => $bot->id, 'user_id' => $request->user()->id, 'direction' => 'outbound',
            'from_number' => $line->number, 'to_number' => '+'.Phone::digits($data['to'])]);
        $lines->dial($line, $call, $bot->max_minutes, false);

        return ApiResponse::created($this->format($call->fresh(self::WITH), false), 'Calling');
    }

    private function format(PhoneCall $c, bool $mask): array
    {
        $number = $c->otherNumber();

        return ['id' => $c->id, 'direction' => $c->direction, 'status' => $c->status, 'end_reason' => $c->end_reason, 'error' => $c->error,
            'number' => $mask ? Phone::mask($number) : $number, 'line' => $c->line ? ['id' => $c->line->id, 'name' => $c->line->name, 'number' => $c->line->number, 'provider' => (string) ($c->line->provider ?: PhoneLine::TWILIO)] : null,
            'contact' => $c->contact ? ['id' => $c->contact->id, 'name' => $c->contact->name] : null, 'voice_bot' => $c->bot ? ['id' => $c->bot->id, 'name' => $c->bot->name] : null,
            'campaign' => $c->campaign ? ['id' => $c->campaign->id, 'name' => $c->campaign->name] : null, 'is_test' => (bool) $c->user_id && ! $c->line?->isExotel(),
            'provider' => (string) ($c->line?->provider ?: PhoneLine::TWILIO), 'agent' => $c->line?->isExotel() && $c->user ? ['id' => $c->user->id, 'name' => $c->user->name] : null,
            'recording' => $c->recording_status ? ['status' => $c->recording_status, 'seconds' => $c->recording_seconds] : null,
            'flow' => $c->flow ? ['id' => $c->flow->id, 'name' => $c->flow->name] : null,
            'voicemail' => $c->voicemail_status ? ['status' => $c->voicemail_status, 'seconds' => $c->voicemail_seconds] : null,
            'duration_seconds' => $c->duration_seconds, 'answered_at' => $c->answered_at?->toIso8601String(), 'ended_at' => $c->ended_at?->toIso8601String(), 'created_at' => $c->created_at?->toIso8601String()];
    }

    /** The steps of the voice flow the call went through, and the keys pressed. Only for calls a flow answered. */
    private function flowPath(PhoneCall $c): array
    {
        if (! is_array($c->flow_state)) {
            return [];
        }

        return ['path' => array_values(array_map(fn ($h) => ['node_id' => (string) ($h['node_id'] ?? ''), 'type' => (string) ($h['type'] ?? ''), 'label' => (string) ($h['label'] ?? ''),
            'input' => isset($h['input']) ? (string) $h['input'] : null, 'result' => isset($h['result']) ? (string) $h['result'] : null, 'at' => $h['at'] ?? null],
            (array) ($c->flow_state['history'] ?? []))), 'digits' => (string) ($c->flow_state['digits'] ?? '')];
    }
}
