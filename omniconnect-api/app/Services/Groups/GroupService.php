<?php

namespace App\Services\Groups;

use App\Events\Realtime\MessageCreated;
use App\Events\Realtime\MessageStatusChanged;
use App\Exceptions\WhatsAppException;
use App\Models\Business;
use App\Models\Contact;
use App\Models\Group;
use App\Models\GroupJoinRequest;
use App\Models\GroupMessage;
use App\Models\GroupMessagePin;
use App\Models\GroupParticipant;
use App\Models\MediaUpload;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\WhatsApp\WhatsAppCloudService;
use App\Support\Phone;
use App\Support\Realtime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * WhatsApp Groups (Cloud API): create/sync/update/delete groups, invite links, join requests,
 * participant removal, group messages (text/media/template), pins and webhook updates.
 */
class GroupService
{
    /** Customers that can be invited when a group is created (Cloud API limit for business groups). */
    public const MAX_GROUP_CUSTOMERS = 7;

    public const PIN_DURATIONS = ['24h' => 1, '7d' => 7, '30d' => 30];

    public function __construct(private WhatsAppCloudService $cloud) {}

    public function format(Group $g): array
    {
        return [
            'id' => $g->id,
            'wa_group_id' => str_starts_with($g->wa_group_id, 'pending:') ? null : $g->wa_group_id,
            'name' => $g->subject,
            'subject' => $g->subject,
            'description' => $g->description,
            'invite_link' => $g->invite_link,
            'status' => $g->status,
            'participants_count' => (int) $g->participant_count,
            'last_message_at' => $g->last_message_at?->toIso8601String(),
            'created_by' => $g->created_by,
            'created_at' => $g->created_at?->toIso8601String(),
            'updated_at' => $g->updated_at?->toIso8601String(),
        ];
    }

    public function formatMessage(GroupMessage $m): array
    {
        $pin = $m->relationLoaded('pin') ? $m->pin : $m->pin()->first();

        return [
            'id' => $m->id,
            'group_id' => $m->group_id,
            'conversation_id' => null,
            'wamid' => $m->wamid,
            'direction' => $m->direction,
            'type' => $m->type,
            'text' => $m->type === 'text' ? $m->body : ($m->caption ?? $m->body),
            'media' => $m->media_url ? [
                'url' => str_starts_with($m->media_url, 'meta:') ? url('/api/v1/groups/'.$m->group_id.'/messages/'.$m->id.'/media') : $m->media_url,
                'mime_type' => $m->media_mime_type,
                'caption' => $m->caption,
            ] : null,
            'template' => $m->template_name ? ['name' => $m->template_name, 'variables' => $m->template_variables ?? (object) []] : null,
            'sender' => $m->direction === 'in'
                ? ['id' => $m->sender_wa_id, 'name' => $m->sender_name ?: '+'.$m->sender_wa_id, 'type' => 'customer']
                : ['id' => $m->sent_by_user_id, 'name' => $m->sent_by_user_id ? (User::find($m->sent_by_user_id)?->name ?? 'Agent') : 'Business', 'type' => 'agent'],
            'status' => $m->direction === 'in' ? null : $m->status,
            'error' => $m->error_message ? ['code' => 'FAILED', 'message' => $m->error_message] : null,
            'pin' => $pin && (! $pin->expires_at || $pin->expires_at->isFuture())
                ? ['pinned_at' => $pin->pinned_at?->toIso8601String(), 'expires_at' => $pin->expires_at?->toIso8601String()] : null,
            'created_at' => $m->created_at?->toIso8601String(),
        ];
    }

    // ── Groups ───────────────────────────────────────────────────────────────

    /** Pulls the business's groups from WhatsApp. */
    public function sync(Business $b): int
    {
        $phoneId = $this->cloud->phoneNumberId($b);
        $synced = 0;
        $after = null;
        do {
            $res = $this->cloud->graph($b, 'GET', $phoneId.'/groups', array_filter(['limit' => 100, 'after' => $after]));
            foreach ($res['data']['groups'] ?? $res['data'] ?? [] as $row) {
                if (empty($row['id'])) {
                    continue;
                }
                $group = Group::firstOrNew(['wa_group_id' => $row['id']]);
                $group->fill(['business_id' => $b->id, 'subject' => $row['subject'] ?? $group->subject ?? 'WhatsApp group', 'status' => 'active']);
                $group->save();
                $this->refreshDetails($b, $group);
                $synced++;
            }
            $after = $res['paging']['cursors']['after'] ?? null;
        } while ($after && ! empty($res['paging']['next']));

        return $synced;
    }

    public function refreshDetails(Business $b, Group $group): Group
    {
        if (str_starts_with($group->wa_group_id, 'pending:')) {
            return $group;
        }
        try {
            $d = $this->cloud->graph($b, 'GET', $group->wa_group_id, ['fields' => 'subject,description,participants,total_participant_count,suspended']);
        } catch (WhatsAppException) {
            return $group;
        }
        $group->update(array_filter([
            'subject' => $d['subject'] ?? null,
            'description' => $d['description'] ?? null,
            'participant_count' => $d['total_participant_count'] ?? count($d['participants'] ?? []),
            'status' => ! empty($d['suspended']) ? 'suspended' : 'active',
        ], fn ($v) => $v !== null));
        foreach ($d['participants'] ?? [] as $p) {
            $wa = Phone::digits($p['wa_id'] ?? '');
            if ($wa === '') {
                continue;
            }
            GroupParticipant::updateOrCreate(['group_id' => $group->id, 'wa_id' => $wa], [
                'business_id' => $group->business_id,
                'contact_id' => Contact::where('wa_id', $wa)->value('id'),
                'status' => 'joined',
                'joined_at' => now(),
            ]);
        }

        return $group;
    }

    public function create(Business $b, string $subject, ?string $description, array $participants, User $actor): Group
    {
        $parsed = array_map(fn ($p) => ['raw' => (string) $p, 'phone' => Phone::parse((string) $p)], $participants);
        $invalid = array_values(array_map(fn ($x) => $x['raw'], array_filter($parsed, fn ($x) => ! $x['phone']['valid'])));
        if ($invalid) {
            throw ValidationException::withMessages(['participants' => 'Add the country code to: '.implode(', ', array_slice($invalid, 0, 5)).(count($invalid) > 5 ? '…' : '').' (for example +919876543210).']);
        }
        $participants = array_values(array_unique(array_map(fn ($x) => $x['phone']['wa_id'], $parsed)));
        if (count($participants) > self::MAX_GROUP_CUSTOMERS) {
            throw ValidationException::withMessages(['participants' => 'A group can be created with at most '.self::MAX_GROUP_CUSTOMERS.' customers.']);
        }
        $res = $this->cloud->graph($b, 'POST', $this->cloud->phoneNumberId($b).'/groups', array_filter([
            'messaging_product' => 'whatsapp',
            'subject' => $subject,
            'description' => $description,
        ]));
        $waGroupId = $res['id'] ?? $res['group_id'] ?? ('pending:'.($res['request_id'] ?? uniqid('', true)));

        $group = Group::create([
            'business_id' => $b->id,
            'wa_group_id' => $waGroupId,
            'subject' => $subject,
            'description' => $description,
            'invite_link' => $res['invite_link'] ?? null,
            'status' => 'active',
            'created_by' => $actor->id,
        ]);
        foreach ($participants as $wa) {
            GroupParticipant::create([
                'business_id' => $b->id, 'group_id' => $group->id, 'wa_id' => $wa,
                'contact_id' => Contact::where('wa_id', $wa)->value('id'), 'status' => 'pending',
            ]);
        }

        return $group;
    }

    public function update(Business $b, Group $group, array $data): Group
    {
        $payload = array_filter(['subject' => $data['name'] ?? $data['subject'] ?? null, 'description' => $data['description'] ?? null], fn ($v) => $v !== null);
        if ($payload) {
            $this->cloud->graph($b, 'POST', $this->waId($group), ['messaging_product' => 'whatsapp'] + $payload);
            $group->update($payload);
        }

        return $group;
    }

    public function delete(Business $b, Group $group): void
    {
        if (! str_starts_with($group->wa_group_id, 'pending:')) {
            $this->cloud->graph($b, 'DELETE', $group->wa_group_id, ['messaging_product' => 'whatsapp']);
        }
        $group->delete();
    }

    public function inviteLink(Business $b, Group $group, bool $reset = false): string
    {
        $res = $this->cloud->graph($b, $reset ? 'POST' : 'GET', $this->waId($group).'/invite_link', $reset ? ['messaging_product' => 'whatsapp'] : []);
        $link = (string) ($res['invite_link'] ?? $res['link'] ?? '');
        if ($link !== '') {
            $group->update(['invite_link' => $link]);
        }

        return $link;
    }

    public function removeParticipants(Business $b, Group $group, array $waIds): int
    {
        $waIds = array_values(array_filter(array_map([Phone::class, 'digits'], $waIds)));
        $this->cloud->graph($b, 'DELETE', $this->waId($group).'/participants', [
            'messaging_product' => 'whatsapp',
            'participants' => array_map(fn ($w) => ['user' => $w], $waIds),
        ]);
        $n = GroupParticipant::where('group_id', $group->id)->whereIn('wa_id', $waIds)->update(['status' => 'removed', 'left_at' => now()]);
        $group->update(['participant_count' => max(0, $group->participant_count - $n)]);

        return $n;
    }

    public function joinRequests(Business $b, Group $group): array
    {
        try {
            $res = $this->cloud->graph($b, 'GET', $this->waId($group).'/join_requests');
            foreach ($res['data'] ?? [] as $r) {
                if (empty($r['join_request_id'])) {
                    continue;
                }
                GroupJoinRequest::firstOrCreate(['join_request_id' => $r['join_request_id']], [
                    'business_id' => $group->business_id, 'group_id' => $group->id,
                    'wa_id' => Phone::digits($r['wa_id'] ?? ''), 'status' => 'pending',
                ]);
            }
        } catch (WhatsAppException $e) {
            if ($e->status === 409) {
                throw $e;
            }
        }

        return GroupJoinRequest::where('group_id', $group->id)->where('status', 'pending')->latest()->get()
            ->map(fn ($r) => ['id' => $r->id, 'join_request_id' => $r->join_request_id, 'wa_id' => $r->wa_id, 'name' => $r->display_name, 'requested_at' => $r->created_at?->toIso8601String()])
            ->all();
    }

    /** @param  string[]  $participants  wa_ids or join request ids */
    public function decideJoinRequests(Business $b, Group $group, array $participants, bool $approve, User $actor): int
    {
        $rows = GroupJoinRequest::where('group_id', $group->id)->where('status', 'pending')
            ->where(fn ($q) => $q->whereIn('wa_id', array_map([Phone::class, 'digits'], $participants))->orWhereIn('join_request_id', $participants)->orWhereIn('id', array_filter($participants, fn ($p) => strlen($p) === 36)))
            ->get();
        if ($rows->isEmpty()) {
            throw ValidationException::withMessages(['participants' => 'No pending join requests match.']);
        }
        $this->cloud->graph($b, $approve ? 'POST' : 'DELETE', $this->waId($group).'/join_requests', [
            'messaging_product' => 'whatsapp',
            'join_requests' => $rows->pluck('join_request_id')->all(),
        ]);
        foreach ($rows as $r) {
            $r->update(['status' => $approve ? 'approved' : 'rejected', 'decided_by' => $actor->id, 'decided_at' => now()]);
            if ($approve) {
                GroupParticipant::updateOrCreate(['group_id' => $group->id, 'wa_id' => $r->wa_id], [
                    'business_id' => $group->business_id, 'status' => 'joined', 'joined_at' => now(), 'display_name' => $r->display_name,
                ]);
            }
        }
        if ($approve) {
            $group->update(['participant_count' => GroupParticipant::where('group_id', $group->id)->where('status', 'joined')->count()]);
        }

        return $rows->count();
    }

    // ── Messages ─────────────────────────────────────────────────────────────

    public function sendText(Business $b, Group $group, string $text, User $actor): GroupMessage
    {
        return $this->send($b, $group, ['type' => 'text', 'body' => $text], ['type' => 'text', 'text' => ['body' => $text]], $actor);
    }

    public function sendMedia(Business $b, Group $group, MediaUpload $upload, ?string $caption, User $actor): GroupMessage
    {
        $type = in_array($upload->media_type, ['image', 'video', 'audio', 'document'], true) ? $upload->media_type : 'document';
        $caption = $type === 'audio' ? null : ($caption ?: null);

        return $this->send($b, $group, [
            'type' => $type, 'caption' => $caption, 'media_url' => $upload->publicUrl(), 'media_mime_type' => $upload->mime_type,
        ], function () use ($b, $upload, $type, $caption) {
            $id = $upload->meta_media_id ?: $this->cloud->uploadMedia($b, (string) Storage::disk($upload->disk)->get($upload->path), (string) $upload->mime_type, (string) ($upload->original_name ?: basename($upload->path)));
            $upload->forceFill(['meta_media_id' => $id])->save();

            return ['type' => $type, $type => array_filter(['id' => $id, 'caption' => $caption, 'filename' => $type === 'document' ? $upload->original_name : null])];
        }, $actor);
    }

    public function sendTemplate(Business $b, Group $group, MessageTemplate $t, array $components, array $variables, User $actor): GroupMessage
    {
        if (! $t->isApproved()) {
            throw ValidationException::withMessages(['name' => 'Only approved templates can be sent.']);
        }

        return $this->send($b, $group, [
            'type' => 'template', 'template_name' => $t->name, 'template_variables' => $variables ?: null,
            'body' => \App\Services\Inbox\OutboundMessageService::renderTemplateBody($t, $components),
        ], ['type' => 'template', 'template' => array_filter(['name' => $t->name, 'language' => ['code' => $t->language], 'components' => $components ?: null])], $actor);
    }

    public function pin(Business $b, Group $group, GroupMessage $m, string $duration, User $actor): GroupMessagePin
    {
        $days = self::PIN_DURATIONS[$duration] ?? null;
        if (! $days) {
            throw ValidationException::withMessages(['duration' => 'Duration must be one of 24h, 7d, 30d.']);
        }
        if (! $m->wamid) {
            throw ValidationException::withMessages(['message' => 'This message was not delivered to WhatsApp and cannot be pinned.']);
        }
        $this->cloud->graph($b, 'POST', $this->cloud->phoneNumberId($b).'/messages', [
            'messaging_product' => 'whatsapp', 'recipient_type' => 'group', 'to' => $this->waId($group),
            'type' => 'pin', 'pin' => ['type' => 'pin', 'message_id' => $m->wamid, 'expiration_days' => $days],
        ]);

        return GroupMessagePin::updateOrCreate(['group_message_id' => $m->id], [
            'business_id' => $group->business_id, 'group_id' => $group->id, 'pinned_by' => $actor->id,
            'pinned_at' => now(), 'expires_at' => now()->addDays($days),
        ]);
    }

    public function unpin(Business $b, Group $group, GroupMessage $m): void
    {
        if ($m->wamid) {
            $this->cloud->graph($b, 'POST', $this->cloud->phoneNumberId($b).'/messages', [
                'messaging_product' => 'whatsapp', 'recipient_type' => 'group', 'to' => $this->waId($group),
                'type' => 'pin', 'pin' => ['type' => 'unpin', 'message_id' => $m->wamid],
            ]);
        }
        GroupMessagePin::where('group_message_id', $m->id)->delete();
    }

    public function markRead(Business $b, GroupMessage $m): void
    {
        if ($m->direction === 'in' && $m->wamid) {
            $this->cloud->markRead($b, $m->wamid);
        }
        if ($m->direction === 'in') {
            $m->update(['status' => 'read']);
        }
    }

    /** @return array{contents: string, mime_type: string} */
    public function downloadMedia(Business $b, GroupMessage $m): array
    {
        if (! $m->media_url) {
            throw ValidationException::withMessages(['message' => 'This message has no media.']);
        }
        if (str_starts_with($m->media_url, 'meta:')) {
            $media = $this->cloud->downloadMedia($b, substr($m->media_url, 5));

            return ['contents' => $media['contents'], 'mime_type' => $media['mime_type'] ?: ($m->media_mime_type ?: 'application/octet-stream')];
        }
        $path = parse_url($m->media_url, PHP_URL_PATH);
        $relative = $path ? ltrim(preg_replace('#^/storage/#', '', $path), '/') : null;
        if ($relative && Storage::disk('public')->exists($relative)) {
            return ['contents' => Storage::disk('public')->get($relative), 'mime_type' => $m->media_mime_type ?: 'application/octet-stream'];
        }
        throw ValidationException::withMessages(['message' => 'The media file is no longer available.']);
    }

    // ── Webhooks ─────────────────────────────────────────────────────────────

    public function handleInboundMessage(Business $b, array $msg, ?string $profileName): void
    {
        $group = Group::where('wa_group_id', $msg['group_id'])->first() ?? Group::create([
            'business_id' => $b->id, 'wa_group_id' => $msg['group_id'], 'subject' => 'WhatsApp group', 'status' => 'active',
        ]);
        $type = (string) ($msg['type'] ?? 'text');
        $media = in_array($type, ['image', 'video', 'audio', 'document', 'sticker'], true) ? ($msg[$type] ?? []) : null;
        $at = isset($msg['timestamp']) ? Carbon::createFromTimestamp((int) $msg['timestamp']) : now();

        $m = new GroupMessage([
            'business_id' => $b->id,
            'group_id' => $group->id,
            'wamid' => $msg['id'],
            'direction' => 'in',
            'type' => mb_substr($type, 0, 16),
            'body' => $msg['text']['body'] ?? $msg['button']['text'] ?? $msg['interactive']['button_reply']['title'] ?? null,
            'media_url' => ! empty($media['id']) ? 'meta:'.$media['id'] : null,
            'media_mime_type' => $media['mime_type'] ?? null,
            'caption' => $media['caption'] ?? null,
            'sender_wa_id' => Phone::digits($msg['from'] ?? ''),
            'sender_name' => $profileName,
            'status' => 'delivered',
            'sent_at' => $at,
        ]);
        $m->created_at = $at;
        $m->save();
        $group->update(['last_message_at' => $at]);
        Realtime::emit(new MessageCreated($b->id, ['group_id' => $group->id, 'message' => $this->formatMessage($m)]));
    }

    public function handleStatus(Business $b, array $s): void
    {
        $m = GroupMessage::where('wamid', $s['id'] ?? '')->first();
        if (! $m) {
            return;
        }
        $rank = ['queued' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];
        $status = strtolower((string) ($s['status'] ?? ''));
        if ($status === 'failed') {
            if (in_array($m->status, ['delivered', 'read'], true)) {
                return;
            }
            $m->update(['status' => 'failed', 'error_message' => $s['errors'][0]['message'] ?? $s['errors'][0]['title'] ?? 'Delivery failed.']);
        } elseif (isset($rank[$status]) && ($rank[$m->status] ?? -1) < $rank[$status]) {
            $m->update(['status' => $status]);
        } else {
            return;
        }
        Realtime::emit(new MessageStatusChanged($b->id, ['group_id' => $m->group_id, 'message_id' => $m->id, 'status' => $m->status]));
    }

    public function handleWebhookField(Business $b, string $field, array $value): void
    {
        foreach ($value['groups'] ?? [$value] as $g) {
            $groupId = $g['group_id'] ?? $g['id'] ?? null;
            $type = (string) ($g['type'] ?? $field);
            $group = $groupId ? Group::where('wa_group_id', $groupId)->first() : null;

            if ($type === 'group_create' || ($field === 'group_lifecycle_update' && ! empty($g['request_id']))) {
                $pending = ! empty($g['request_id']) ? Group::where('wa_group_id', 'pending:'.$g['request_id'])->first() : null;
                $target = $pending ?? $group;
                if (! empty($g['errors'])) {
                    $target?->update(['status' => 'deleted']);

                    continue;
                }
                if ($target && $groupId) {
                    $target->update(array_filter([
                        'wa_group_id' => $groupId,
                        'invite_link' => $g['invite_link'] ?? null,
                        'subject' => $g['subject'] ?? null,
                        'description' => $g['description'] ?? null,
                        'status' => 'active',
                    ], fn ($v) => $v !== null));
                } elseif ($groupId) {
                    Group::create(['business_id' => $b->id, 'wa_group_id' => $groupId, 'subject' => $g['subject'] ?? 'WhatsApp group',
                        'description' => $g['description'] ?? null, 'invite_link' => $g['invite_link'] ?? null, 'status' => 'active']);
                }

                continue;
            }
            if (! $group) {
                continue;
            }
            switch ($type) {
                case 'group_delete':
                    $group->update(['status' => 'deleted']);
                    break;
                case 'group_suspend':
                    $group->update(['status' => 'suspended']);
                    break;
                case 'group_suspend_cleared':
                    $group->update(['status' => 'active']);
                    break;
                case 'group_participants_add':
                    foreach ($g['added_participants'] ?? [] as $p) {
                        $wa = Phone::digits($p['wa_id'] ?? $p['input'] ?? '');
                        if ($wa !== '') {
                            GroupParticipant::updateOrCreate(['group_id' => $group->id, 'wa_id' => $wa], [
                                'business_id' => $b->id, 'status' => 'joined', 'joined_at' => now(), 'left_at' => null,
                                'contact_id' => Contact::where('wa_id', $wa)->value('id'),
                            ]);
                        }
                    }
                    $group->update(['participant_count' => GroupParticipant::where('group_id', $group->id)->where('status', 'joined')->count()]);
                    break;
                case 'group_participants_remove':
                    $was = array_map(fn ($p) => Phone::digits($p['wa_id'] ?? $p['input'] ?? ''), $g['removed_participants'] ?? []);
                    GroupParticipant::where('group_id', $group->id)->whereIn('wa_id', $was)->update(['status' => 'left', 'left_at' => now()]);
                    $group->update(['participant_count' => GroupParticipant::where('group_id', $group->id)->where('status', 'joined')->count()]);
                    break;
                case 'group_join_request_created':
                    if (! empty($g['join_request_id'])) {
                        GroupJoinRequest::firstOrCreate(['join_request_id' => $g['join_request_id']], [
                            'business_id' => $b->id, 'group_id' => $group->id, 'wa_id' => Phone::digits($g['wa_id'] ?? ''), 'status' => 'pending',
                        ]);
                    }
                    break;
                case 'group_join_request_revoked':
                    GroupJoinRequest::where('join_request_id', $g['join_request_id'] ?? '')->update(['status' => 'rejected', 'decided_at' => now()]);
                    break;
                case 'group_settings_update':
                    $group->update(array_filter([
                        'subject' => ($g['subject']['update_successful'] ?? false) ? ($g['subject']['text'] ?? null) : null,
                        'description' => ($g['description']['update_successful'] ?? false) ? ($g['description']['text'] ?? null) : null,
                    ], fn ($v) => $v !== null));
                    break;
            }
        }
    }

    // ── internals ────────────────────────────────────────────────────────────

    private function send(Business $b, Group $group, array $row, array|callable $payload, User $actor): GroupMessage
    {
        $m = GroupMessage::create($row + [
            'business_id' => $group->business_id, 'group_id' => $group->id, 'direction' => 'out',
            'sent_by_user_id' => $actor->id, 'status' => 'queued',
        ]);
        try {
            $body = is_callable($payload) ? $payload() : $payload;
            $res = $this->cloud->graph($b, 'POST', $this->cloud->phoneNumberId($b).'/messages', array_merge([
                'messaging_product' => 'whatsapp', 'recipient_type' => 'group', 'to' => $this->waId($group),
            ], $body));
            $m->update(['wamid' => $res['messages'][0]['id'] ?? null, 'status' => 'sent', 'sent_at' => now()]);
        } catch (WhatsAppException $e) {
            $m->update(['status' => 'failed', 'error_message' => $e->getMessage()]);
        }
        $group->update(['last_message_at' => now()]);
        Realtime::emit(new MessageCreated($b->id, ['group_id' => $group->id, 'message' => $this->formatMessage($m)]));

        return $m;
    }

    private function waId(Group $group): string
    {
        if (str_starts_with($group->wa_group_id, 'pending:')) {
            throw ValidationException::withMessages(['group' => 'WhatsApp is still creating this group. Try again in a moment.']);
        }

        return $group->wa_group_id;
    }
}
