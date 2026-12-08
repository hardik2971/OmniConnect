<?php

namespace App\Http\Controllers\Api\V1\Settings;

use App\Http\Controllers\Controller;
use App\Models\TeamInboxSetting;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /team-inbox-settings — the caller's personal inbox preferences. */
class TeamInboxSettingController extends Controller
{
    private const FIELDS = ['show_agent_name', 'show_typing_indicator', 'enable_whatsapp_call', 'call_request_language', 'auto_assignment_enabled'];

    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success($this->format($this->row($request)));
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'show_agent_name' => 'sometimes|boolean',
            'show_typing_indicator' => 'sometimes|boolean',
            'enable_whatsapp_call' => 'sometimes|boolean',
            'call_request_language' => 'sometimes|string|max:16',
            'auto_assignment_enabled' => 'sometimes|boolean',
        ]);
        $row = $this->row($request);
        $row->update($data);

        return ApiResponse::success($this->format($row->fresh()), 'Settings saved');
    }

    private function row(Request $request): TeamInboxSetting
    {
        return TeamInboxSetting::firstOrCreate(['user_id' => $request->user()->id])->refresh();
    }

    private function format(TeamInboxSetting $s): array
    {
        return collect(self::FIELDS)->mapWithKeys(fn ($f) => [$f => $s->{$f}])->all() + ['updated_at' => $s->updated_at?->toIso8601String()];
    }
}
