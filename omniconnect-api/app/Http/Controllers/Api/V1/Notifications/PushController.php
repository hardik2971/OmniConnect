<?php

namespace App\Http\Controllers\Api\V1\Notifications;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\PushSubscription;
use App\Services\Notifications\PushService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /push — browser (Web Push) / device subscriptions for the caller. */
class PushController extends Controller
{
    public function __construct(private PushService $push) {}

    /** Accepts a PushSubscriptionJSON ({endpoint, keys:{p256dh, auth}}) or {provider, token, device_id, platform}. */
    public function subscribe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => 'required_without:token|nullable|url|max:2048',
            'keys' => 'required_with:endpoint|nullable|array',
            'keys.p256dh' => 'required_with:endpoint|nullable|string|max:255',
            'keys.auth' => 'required_with:endpoint|nullable|string|max:255',
            'subscription' => 'nullable|array',
            'token' => 'required_without:endpoint|nullable|string|max:4096',
            'provider' => 'nullable|in:webpush,fcm,apns',
            'platform' => 'nullable|in:web,android,ios',
            'device_id' => 'nullable|string|max:191',
        ]);
        $provider = $data['provider'] ?? (! empty($data['endpoint']) ? 'webpush' : 'fcm');
        $deviceId = $data['device_id'] ?? hash('sha256', (string) ($data['endpoint'] ?? $data['token']));
        $user = $request->user();

        $sub = PushSubscription::updateOrCreate(['user_id' => $user->id, 'device_id' => $deviceId], [
            'provider' => $provider,
            'platform' => $data['platform'] ?? ($provider === 'webpush' ? 'web' : null),
            'endpoint' => $data['endpoint'] ?? null,
            'endpoint_hash' => ! empty($data['endpoint']) ? hash('sha256', $data['endpoint']) : null,
            'p256dh' => $data['keys']['p256dh'] ?? null,
            'auth' => $data['keys']['auth'] ?? null,
            'token' => $data['token'] ?? null,
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 512),
            'is_active' => true,
            'last_used_at' => now(),
        ]);

        return ApiResponse::created(['id' => $sub->id, 'provider' => $sub->provider, 'push_configured' => $this->push->transports()[$sub->provider] ?? false], 'Subscribed');
    }

    public function unsubscribe(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => 'required_without_all:device_id,token|nullable|string|max:2048', 'device_id' => 'nullable|string|max:191', 'token' => 'nullable|string|max:4096']);
        $q = PushSubscription::where('user_id', $request->user()->id);
        if (! empty($data['endpoint'])) {
            $q->where('endpoint_hash', hash('sha256', $data['endpoint']));
        } elseif (! empty($data['device_id'])) {
            $q->where('device_id', $data['device_id']);
        } else {
            $q->where('token', $data['token']);
        }
        $n = $q->delete();

        return ApiResponse::success(['removed' => $n], 'Unsubscribed');
    }

    public function test(Request $request): JsonResponse
    {
        if (! $this->push->isConfigured()) {
            return ApiResponse::error('Web push is not configured on the server (VAPID_PUBLIC_KEY / VAPID_PRIVATE_KEY).', 503);
        }
        $subs = PushSubscription::where('user_id', $request->user()->id)->where('is_active', true)->where('provider', 'webpush')->get();
        if ($subs->isEmpty()) {
            return ApiResponse::error('This browser is not subscribed to push notifications yet.', 404);
        }
        $results = [];
        foreach ($subs as $sub) {
            $r = $this->push->deliver($sub, $this->push->payload(Tenant::idOrFail(), ['title' => 'Test notification', 'body' => 'Push notifications are working.', 'type' => 'system']));
            $results[] = ['id' => $sub->id, 'ok' => $r === true, 'error' => $r === true ? null : $r];
        }
        $ok = count(array_filter($results, fn ($r) => $r['ok']));

        return ApiResponse::success(['sent' => $ok, 'results' => $results], $ok ? 'Test notification sent' : 'Push delivery failed');
    }

    /** Service-worker action ("Mark as read") authenticated by the signed action token — no session needed. */
    public function markReadAction(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => 'required_without:action_token|nullable|string|max:2048', 'action_token' => 'nullable|string|max:2048']);
        $claims = $this->push->verifyActionToken($data['token'] ?? $data['action_token']);
        if (! $claims) {
            return ApiResponse::error('Invalid or expired action token.', 401);
        }
        $n = Tenant::run($claims['business_id'], fn () => Notification::find($claims['notification_id']));
        if ($n && ! $n->read_at) {
            Tenant::run($claims['business_id'], fn () => $n->update(['read_at' => now()]));
            if ($n->conversation_id) {
                Tenant::run($claims['business_id'], fn () => \App\Models\Conversation::where('id', $n->conversation_id)->update(['unread_count' => 0]));
            }
        }

        return ApiResponse::success(['notification_id' => $claims['notification_id']], 'Marked as read');
    }
}
