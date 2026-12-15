<?php

namespace App\Http\Controllers\Api\V1\Phone;

use App\Http\Controllers\Controller;
use App\Models\PhoneCall;
use App\Models\PhoneLine;
use App\Models\VoiceBot;
use App\Services\Inbox\ConversationService;
use App\Services\Phone\PhoneAgent;
use App\Services\Phone\PhoneLineService;
use App\Support\ApiResponse;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /phone/calls — ordinary phone calls held by voice bots. */
class PhoneCallController extends Controller
{
    private const WITH = ['contact:id,name', 'bot:id,name', 'campaign:id,name', 'line:id,name,number'];

    public function index(Request $request): JsonResponse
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
        $mask = app(ConversationService::class)->shouldMaskPhones($request->user());

        return ApiResponse::paginated($q->latest()->orderByDesc('id')->paginate((int) ($f['per_page'] ?? 20)), 'OK', fn ($c) => $this->format($c, $mask));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $c = PhoneCall::with([...self::WITH, 'turns'])->findOrFail($id);

        return ApiResponse::success($this->format($c, app(ConversationService::class)->shouldMaskPhones($request->user()))
            + ['transcript' => $c->turns->map(fn ($t) => ['speaker' => $t->speaker, 'text' => $t->text, 'at' => $t->created_at?->toIso8601String()])->all()]);
    }

    /** Lets a bot call one number, to try it out. */
    public function store(Request $request, PhoneLineService $lines, PhoneAgent $agent): JsonResponse
    {
        $data = $request->validate(['phone_line_id' => 'required|uuid', 'voice_bot_id' => 'required|uuid', 'to' => ['required', 'string', 'regex:/^\+[0-9 ()\-]{8,24}$/']],
            ['to.regex' => 'Write the number with its country code, like +14155550123.']);
        $line = PhoneLine::where('status', PhoneLine::CONNECTED)->findOrFail($data['phone_line_id']);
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
            'number' => $mask ? Phone::mask($number) : $number, 'line' => $c->line ? ['id' => $c->line->id, 'name' => $c->line->name, 'number' => $c->line->number] : null,
            'contact' => $c->contact ? ['id' => $c->contact->id, 'name' => $c->contact->name] : null, 'voice_bot' => $c->bot ? ['id' => $c->bot->id, 'name' => $c->bot->name] : null,
            'campaign' => $c->campaign ? ['id' => $c->campaign->id, 'name' => $c->campaign->name] : null, 'is_test' => (bool) $c->user_id,
            'duration_seconds' => $c->duration_seconds, 'answered_at' => $c->answered_at?->toIso8601String(), 'ended_at' => $c->ended_at?->toIso8601String(), 'created_at' => $c->created_at?->toIso8601String()];
    }
}
