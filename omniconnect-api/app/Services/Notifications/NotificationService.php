<?php

namespace App\Services\Notifications;

use App\Events\Realtime\NotificationCreated;
use App\Models\BusinessUser;
use App\Models\Notification;
use App\Models\NotificationPreference;
use App\Support\Realtime;
use App\Support\Tenant;
use Illuminate\Support\Facades\Log;

/**
 * In-app notifications (+ realtime + web push). Respects each member's notification preferences:
 * in_app_enabled / muted_types for the bell, allow_desktop + {event}_desktop for push.
 */
class NotificationService
{
    public const TYPES = ['conversation', 'appointment', 'campaign', 'payment', 'system', 'automation', 'call', 'order', 'template'];

    public const EVENTS = ['msg_received', 'chat_initiated', 'assigned_agent', 'assigned_team', 'assigned_message'];

    public function __construct(private PushService $push) {}

    /**
     * @param  array|string  $userIds  one id, a list of ids, or [] / '*' for every member of the business
     * @param  array  $data  free data; recognised keys: conversation_id, message_id, event, link
     * @return Notification[] created rows
     */
    public function notify(string $businessId, array|string $userIds, string $type, string $title, ?string $body = null, array $data = [])
    {
        return Tenant::run($businessId, function () use ($businessId, $userIds, $type, $title, $body, $data) {
            $broadcastAll = $userIds === '*' || $userIds === [] || $userIds === '';
            $targets = $broadcastAll ? [null] : array_values(array_unique((array) $userIds));
            $event = $data['event'] ?? null;
            $created = [];

            foreach ($targets as $userId) {
                if ($userId !== null && ! $this->wantsInApp($businessId, $userId, $type)) {
                    continue;
                }
                $notification = Notification::create([
                    'business_id' => $businessId,
                    'user_id' => $userId,
                    'conversation_id' => $data['conversation_id'] ?? null,
                    'message_id' => $data['message_id'] ?? null,
                    'type' => $type,
                    'event' => $event,
                    'title' => mb_substr($title, 0, 255),
                    'body' => $body !== null ? mb_substr($body, 0, 512) : null,
                    'link' => $data['link'] ?? (isset($data['conversation_id']) ? '/inbox?c='.$data['conversation_id'] : null),
                    'data' => array_diff_key($data, array_flip(['conversation_id', 'message_id', 'event', 'link'])) ?: null,
                ]);
                $created[] = $notification;
                Realtime::emit(new NotificationCreated($businessId, $this->format($notification)));
            }

            if ($created) {
                try {
                    $this->push->sendToUsers($businessId, $broadcastAll ? null : $targets, [
                        'title' => $data['push_title'] ?? $title,
                        'body' => $body,
                        'type' => $type,
                        'event' => $event,
                        'url' => $created[0]->link ?? '/notifications',
                        'notification_id' => count($created) === 1 ? $created[0]->id : null,
                        'conversation_id' => $data['conversation_id'] ?? null,
                        'message_id' => $data['message_id'] ?? null,
                    ]);
                } catch (\Throwable $e) {
                    Log::warning('Push fan-out failed', ['error' => $e->getMessage()]);
                }
            }

            return $created;
        });
    }

    public function format(Notification $n): array
    {
        return [
            'id' => $n->id,
            'user_id' => $n->user_id,
            'type' => $n->type,
            'event' => $n->event,
            'title' => $n->title,
            'body' => $n->body,
            'description' => $n->body,
            'link' => $n->link,
            'conversation_id' => $n->conversation_id,
            'message_id' => $n->message_id,
            'data' => $n->data,
            'is_read' => $n->read_at !== null,
            'read_at' => $n->read_at?->toIso8601String(),
            'created_at' => $n->created_at?->toIso8601String(),
        ];
    }

    /**
     * Notifications a member can see: their own plus business-wide ones. Business-wide rows are created
     * once for everybody, so the member's preferences (bell off / muted types) are applied here.
     */
    public function visibleTo(string $userId)
    {
        $pref = NotificationPreference::where('user_id', $userId)->first();
        $inApp = $pref ? (bool) $pref->in_app_enabled : true;
        $muted = $pref ? array_values((array) $pref->muted_types) : [];

        return Notification::query()->where(function ($q) use ($userId, $inApp, $muted) {
            $q->where('user_id', $userId)->orWhere(function ($q) use ($inApp, $muted) {
                $q->whereNull('user_id');
                if (! $inApp) {
                    $q->whereRaw('1 = 0');
                } elseif ($muted) {
                    $q->whereNotIn('type', $muted);
                }
            });
        });
    }

    /** Opening a conversation clears its notification badges. */
    public function markConversationRead(string $conversationId): void
    {
        Notification::where('conversation_id', $conversationId)->whereNull('read_at')->update(['read_at' => now()]);
    }

    public function preferencesFor(string $businessId, string $userId): NotificationPreference
    {
        return Tenant::run($businessId, fn () => NotificationPreference::firstOrCreate(['user_id' => $userId], ['business_id' => $businessId])->refresh());
    }

    private function wantsInApp(string $businessId, string $userId, string $type): bool
    {
        if (! BusinessUser::where('business_id', $businessId)->where('user_id', $userId)->where('is_active', true)->exists()) {
            return false;
        }
        $pref = NotificationPreference::where('user_id', $userId)->first();
        if (! $pref) {
            return true;
        }

        return $pref->in_app_enabled && ! in_array($type, (array) $pref->muted_types, true);
    }
}
