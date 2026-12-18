<?php

namespace App\Http\Controllers\Api\V1\Phone;

use App\Http\Controllers\Controller;
use App\Models\BotFlow;
use App\Models\PhoneLine;
use App\Services\Phone\PhoneLineService;
use App\Services\Subscriptions\EntitlementService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /phone/lines — Twilio numbers for calls. */
class PhoneLineController extends Controller
{
    public function __construct(private PhoneLineService $lines) {}

    public function index(): JsonResponse
    {
        return ApiResponse::success(PhoneLine::with(['bot', 'flow'])->where('status', PhoneLine::CONNECTED)->orderBy('created_at')->get()->map(fn ($l) => $this->lines->format($l))->all());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'account_sid' => ['required', 'string', 'regex:/^AC[0-9a-f]{32}$/i'], 'auth_token' => 'required|string|max:100',
            'number' => ['required', 'string', 'regex:/^\+?[0-9 ()\-]{8,24}$/'], 'name' => 'nullable|string|max:100', 'voice_bot_id' => $this->botRule(), 'record_calls' => 'sometimes|boolean',
        ], ['account_sid.regex' => 'The account SID starts with AC and has 34 characters.', 'number.regex' => 'Write the number with its country code, like +14155550123.']);
        $this->assertRecordingInPlan($data);

        return ApiResponse::created($this->lines->format($this->lines->connect($data, $request->user())), 'Number connected');
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $line = PhoneLine::where('status', PhoneLine::CONNECTED)->findOrFail($id);
        $data = $request->validate(['name' => 'sometimes|required|string|max:100', 'voice_bot_id' => $this->botRule(), 'record_calls' => 'sometimes|boolean',
            'bot_flow_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('bot_flows', 'id')->where('business_id', Tenant::idOrFail())->where('trigger_type', BotFlow::PHONE_CALL)]]);
        $this->assertRecordingInPlan($data);
        // A line is answered by a voice bot or by a voice flow, never both.
        if (! empty($data['bot_flow_id'])) {
            $data['voice_bot_id'] = null;
        } elseif (! empty($data['voice_bot_id'])) {
            $data['bot_flow_id'] = null;
        }
        $line->update($data);

        return ApiResponse::success($this->lines->format($line->fresh(['bot', 'flow'])), 'Saved');
    }

    /** Turning recording on needs the plan's call_recordings feature; turning it off never does. */
    private function assertRecordingInPlan(array $data): void
    {
        if (! empty($data['record_calls'])) {
            app(EntitlementService::class)->enforceFeature(Tenant::idOrFail(), 'call_recordings');
        }
    }

    public function destroy(string $id): JsonResponse
    {
        $this->lines->disconnect(PhoneLine::findOrFail($id));

        return ApiResponse::success(null, 'Number disconnected');
    }

    private function botRule(): array
    {
        return ['sometimes', 'nullable', 'uuid', Rule::exists('voice_bots', 'id')->where('business_id', Tenant::idOrFail())];
    }
}
