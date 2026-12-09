<?php

namespace App\Http\Controllers\Api\V1\Settings;

use App\Http\Controllers\Controller;
use App\Models\InboxSetting;
use App\Services\Settings\InboxSettingsService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** /inbox-settings — workspace-wide team inbox rules (auto-assign, open-chat cap, auto-solve, welcome message). */
class InboxSettingController extends Controller
{
    public function __construct(private InboxSettingsService $settings) {}

    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success($this->settings->get($request->user()->id));
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'auto_assign_mode' => ['sometimes', 'string', Rule::in(InboxSetting::MODES)],
            'max_open_per_agent' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'auto_resolve_hours' => ['sometimes', 'integer', 'min:0', 'max:720'],
            'welcome_enabled' => ['sometimes', 'boolean'],
            'welcome_message' => ['sometimes', 'nullable', 'string', 'max:1024'],
        ]);
        if (! empty($data['welcome_enabled'])) {
            $text = array_key_exists('welcome_message', $data) ? trim((string) $data['welcome_message']) : $this->settings->get()['welcome_message'];
            if ($text === '') {
                throw ValidationException::withMessages(['welcome_message' => 'Write the welcome message to turn it on.']);
            }
        }

        return ApiResponse::success($this->settings->update($data, $request->user()->id), 'Inbox settings saved');
    }
}
