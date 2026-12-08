<?php

namespace App\Http\Controllers\Api\V1\Notifications;

use App\Http\Controllers\Controller;
use App\Models\NotificationPreference;
use App\Services\Notifications\NotificationService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /notification-preferences — the caller's notification settings for the active business. */
class NotificationPreferenceController extends Controller
{
    public const FLAGS = ['allow_desktop', 'allow_sound', 'msg_received_desktop', 'msg_received_sound', 'chat_initiated_desktop', 'chat_initiated_sound',
        'assigned_agent_desktop', 'assigned_agent_sound', 'assigned_team_desktop', 'assigned_team_sound', 'assigned_message_desktop',
        'assigned_message_sound', 'call_sound', 'available_to_take_calls', 'in_app_enabled'];

    public function __construct(private NotificationService $notifications) {}

    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success($this->format($this->notifications->preferencesFor(Tenant::idOrFail(), $request->user()->id)));
    }

    public function update(Request $request): JsonResponse
    {
        $rules = array_fill_keys(self::FLAGS, 'sometimes|boolean') + [
            'muted_types' => 'sometimes|nullable|array',
            'muted_types.*' => 'string|in:'.implode(',', NotificationService::TYPES),
            'notification_sound' => 'sometimes|string|max:16|regex:/^[a-z0-9_\-]+$/',
            'events' => 'sometimes|array',
        ];
        $data = $request->validate($rules);
        // Nested shape: { events: { msg_received: { desktop: true, sound: false } } }
        foreach ((array) ($data['events'] ?? []) as $event => $channels) {
            foreach (['desktop', 'sound'] as $ch) {
                $key = $event.'_'.$ch;
                if (in_array($key, self::FLAGS, true) && is_array($channels) && array_key_exists($ch, $channels)) {
                    $data[$key] = (bool) $channels[$ch];
                }
            }
        }
        unset($data['events']);
        $pref = $this->notifications->preferencesFor(Tenant::idOrFail(), $request->user()->id);
        $pref->update($data);

        return ApiResponse::success($this->format($pref->fresh()), 'Preferences saved');
    }

    private function format(NotificationPreference $p): array
    {
        $out = [];
        foreach (self::FLAGS as $f) {
            $out[$f] = (bool) $p->{$f};
        }
        $events = [];
        foreach (NotificationService::EVENTS as $e) {
            $events[$e] = ['desktop' => (bool) $p->{$e.'_desktop'}, 'sound' => (bool) $p->{$e.'_sound'}];
        }

        return $out + [
            'muted_types' => $p->muted_types ?? [],
            'notification_sound' => $p->notification_sound,
            'events' => $events,
            'push_configured' => app(\App\Services\Notifications\PushService::class)->isConfigured(),
            'vapid_public_key' => config('services.vapid.public_key'),
        ];
    }
}
