<?php

namespace App\Http\Controllers\Api\V1\Phone;

use App\Http\Controllers\Controller;
use App\Models\PhoneLine;
use App\Services\Phone\PhoneLineService;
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
        return ApiResponse::success(PhoneLine::with('bot')->where('status', PhoneLine::CONNECTED)->orderBy('created_at')->get()->map(fn ($l) => $this->lines->format($l))->all());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'account_sid' => ['required', 'string', 'regex:/^AC[0-9a-f]{32}$/i'], 'auth_token' => 'required|string|max:100',
            'number' => ['required', 'string', 'regex:/^\+?[0-9 ()\-]{8,24}$/'], 'name' => 'nullable|string|max:100', 'voice_bot_id' => $this->botRule(), 'record_calls' => 'sometimes|boolean',
        ], ['account_sid.regex' => 'The account SID starts with AC and has 34 characters.', 'number.regex' => 'Write the number with its country code, like +14155550123.']);

        return ApiResponse::created($this->lines->format($this->lines->connect($data, $request->user())), 'Number connected');
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $line = PhoneLine::where('status', PhoneLine::CONNECTED)->findOrFail($id);
        $line->update($request->validate(['name' => 'sometimes|required|string|max:100', 'voice_bot_id' => $this->botRule(), 'record_calls' => 'sometimes|boolean']));

        return ApiResponse::success($this->lines->format($line->fresh('bot')), 'Saved');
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
