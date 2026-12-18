<?php

namespace App\Http\Controllers\Api\V1\Phone;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\BotFlow;
use App\Models\BusinessUser;
use App\Models\PhoneLine;
use App\Services\Exotel\ExotelClient;
use App\Services\Phone\ExotelLineService;
use App\Services\Phone\PhoneLineService;
use App\Services\Subscriptions\EntitlementService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /phone/lines — numbers for calls, at Twilio or at Exotel. */
class PhoneLineController extends Controller
{
    public function __construct(private PhoneLineService $lines, private ExotelLineService $exotel) {}

    public function index(Request $request): JsonResponse
    {
        $admin = $this->isAdmin($request);

        return ApiResponse::success(PhoneLine::with(['bot', 'flow'])->where('status', PhoneLine::CONNECTED)->orderBy('created_at')->get()->map(fn ($l) => $this->format($l, $admin))->all());
    }

    public function store(Request $request): JsonResponse
    {
        if ($request->input('provider') === PhoneLine::EXOTEL) {
            return $this->storeExotel($request);
        }
        $data = $request->validate([
            'provider' => ['sometimes', Rule::in(PhoneLine::PROVIDERS)],
            'account_sid' => ['required', 'string', 'regex:/^AC[0-9a-f]{32}$/i'], 'auth_token' => 'required|string|max:100',
            'number' => ['required', 'string', 'regex:/^\+?[0-9 ()\-]{8,24}$/'], 'name' => 'nullable|string|max:100', 'voice_bot_id' => $this->botRule(), 'record_calls' => 'sometimes|boolean',
        ], ['account_sid.regex' => 'The account SID starts with AC and has 34 characters.', 'number.regex' => 'Write the number with its country code, like +14155550123.']);
        $this->assertRecordingInPlan($data);

        return ApiResponse::created($this->format($this->lines->connect($data, $request->user()), $this->isAdmin($request)), 'Number connected');
    }

    /** An ExoPhone: the workspace's own Exotel keys, checked with Exotel before saving. */
    private function storeExotel(Request $request): JsonResponse
    {
        $data = $request->validate([
            'provider' => 'required|in:exotel',
            'api_key' => 'required|string|max:100', 'api_token' => 'required|string|max:100', 'account_sid' => 'required|string|max:64',
            'subdomain' => ['required', Rule::in(ExotelClient::SUBDOMAINS)],
            'number' => ['required', 'string', 'regex:/^\+?[0-9 ()\-]{8,24}$/'], 'name' => 'nullable|string|max:100', 'record_calls' => 'sometimes|boolean',
            'voice_bot_id' => 'prohibited', 'bot_flow_id' => 'prohibited',
        ] + $this->exotelSettingsRules(), [
            'number.regex' => 'Write the ExoPhone with its country code, like +918047112345.',
            'subdomain.in' => 'Choose the region of your Exotel account: api.exotel.com (Singapore) or api.in.exotel.com (Mumbai).',
            'voice_bot_id.prohibited' => PhoneLine::EXOTEL_ONLY_CALLS, 'bot_flow_id.prohibited' => PhoneLine::EXOTEL_ONLY_CALLS,
        ]);
        $this->assertRecordingInPlan($data);

        return ApiResponse::created($this->format($this->exotel->connect($data, $request->user()), $this->isAdmin($request)), 'Number connected');
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $line = PhoneLine::where('status', PhoneLine::CONNECTED)->findOrFail($id);
        if ($line->isExotel()) {
            $data = $request->validate(['name' => 'sometimes|required|string|max:100', 'record_calls' => 'sometimes|boolean',
                'voice_bot_id' => 'sometimes|prohibited', 'bot_flow_id' => 'sometimes|prohibited'] + $this->exotelSettingsRules(),
                ['voice_bot_id.prohibited' => PhoneLine::EXOTEL_ONLY_CALLS, 'bot_flow_id.prohibited' => PhoneLine::EXOTEL_ONLY_CALLS]);
            $this->assertRecordingInPlan($data);
            $line->update(array_intersect_key($data, array_flip(['name', 'record_calls'])) + ['settings' => $this->exotel->cleanSettings($data, (array) $line->settings)]);

            return ApiResponse::success($this->format($line->fresh(['bot', 'flow']), $this->isAdmin($request)), 'Saved');
        }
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

        return ApiResponse::success($this->format($line->fresh(['bot', 'flow']), $this->isAdmin($request)), 'Saved');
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
        $line = PhoneLine::findOrFail($id);
        $line->isExotel() ? $this->exotel->disconnect($line) : $this->lines->disconnect($line);

        return ApiResponse::success(null, 'Number disconnected');
    }

    private function botRule(): array
    {
        return ['sometimes', 'nullable', 'uuid', Rule::exists('voice_bots', 'id')->where('business_id', Tenant::idOrFail())];
    }

    /** Who an Exotel line rings: numbers and/or teammates (their own phone in their profile). */
    private function exotelSettingsRules(): array
    {
        return [
            'forward_numbers' => 'sometimes|array|max:'.ExotelLineService::MAX_RING,
            'forward_numbers.*' => ['string', 'regex:/^\+?[0-9 ()\-]{8,24}$/', function ($attr, $value, $fail) {
                if (! ExotelLineService::e164((string) $value)) {
                    $fail('Write each number with its country code, like +919812345678.');
                }
            }],
            'forward_user_ids' => 'sometimes|array|max:'.ExotelLineService::MAX_RING,
            'forward_user_ids.*' => ['uuid', 'distinct', function ($attr, $value, $fail) {
                if (! BusinessUser::where('business_id', Tenant::idOrFail())->where('user_id', $value)->exists()) {
                    $fail('Choose teammates of this workspace.');
                }
            }],
            'business_hours_only' => 'sometimes|boolean',
        ];
    }

    private function format(PhoneLine $l, bool $admin): array
    {
        $out = $this->lines->format($l);
        if (! $l->isExotel()) {
            return $out;
        }
        $extra = $this->exotel->format($l, $admin);
        $people = $extra['settings']['forward_numbers'] || $extra['settings']['forward_user_ids'];

        return array_merge($out, $extra, ['is_answering' => (bool) $people]);
    }

    private function isAdmin(Request $request): bool
    {
        return (bool) array_intersect((array) $request->attributes->get('roles', []), Role::superRoles());
    }
}
