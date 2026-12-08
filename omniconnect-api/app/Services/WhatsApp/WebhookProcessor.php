<?php

namespace App\Services\WhatsApp;

use App\Events\Domain\InboundMessageReceived;
use App\Events\Domain\MessageStatusUpdated;
use App\Events\Realtime\MessageCreated;
use App\Events\Realtime\MessageStatusChanged;
use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\MediaUpload;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\TeamUser;
use App\Services\Calling\CallService;
use App\Services\Contacts\ContactService;
use App\Services\Groups\GroupService;
use App\Services\Inbox\BusinessHoursService;
use App\Services\Inbox\ConversationService;
use App\Services\Inbox\MessageFormatter;
use App\Services\Notifications\NotificationService;
use App\Support\Realtime;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Applies a WhatsApp Business Account webhook delivery: inbound messages (+ reactions, groups, coexistence
 * echoes), delivery statuses (forward-only), template status/category updates, account/phone updates,
 * marketing preferences and calls. Every handler is idempotent (wamid / forward-only status / upserts).
 */
class WebhookProcessor
{
    public function __construct(
        private ContactService $contacts,
        private ConversationService $conversations,
        private MessageFormatter $formatter,
        private NotificationService $notifications,
    ) {}

    public function process(array $payload): void
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            $wabaId = (string) ($entry['id'] ?? '');
            foreach ($entry['changes'] ?? [] as $change) {
                $field = (string) ($change['field'] ?? '');
                $value = (array) ($change['value'] ?? []);
                try {
                    $this->handleChange($wabaId, $field, $value);
                } finally {
                    Tenant::set(null);
                }
            }
        }
    }

    private function handleChange(string $wabaId, string $field, array $value): void
    {
        switch ($field) {
            case 'messages':
                $business = $this->businessByPhone($value['metadata']['phone_number_id'] ?? null) ?? $this->businessByWaba($wabaId);
                if (! $business) {
                    Log::info('WhatsApp webhook for unknown phone number', ['phone_number_id' => $value['metadata']['phone_number_id'] ?? null]);

                    return;
                }
                Tenant::set($business->id);
                $profiles = collect($value['contacts'] ?? [])->mapWithKeys(fn ($c) => [(string) ($c['wa_id'] ?? '') => $c['profile']['name'] ?? null]);
                foreach ($value['messages'] ?? [] as $message) {
                    $this->handleInbound($business, $message, $profiles[(string) ($message['from'] ?? '')] ?? null);
                }
                foreach ($value['statuses'] ?? [] as $status) {
                    $this->handleStatus($business, $status);
                }
                if (! empty($value['calls'])) {
                    app(CallService::class)->handleWebhook($business, $value);
                }

                return;

            case 'smb_message_echoes':
                $business = $this->businessByPhone($value['metadata']['phone_number_id'] ?? null) ?? $this->businessByWaba($wabaId);
                if ($business) {
                    Tenant::set($business->id);
                    foreach ($value['message_echoes'] ?? [] as $echo) {
                        $this->handleEcho($business, $echo);
                    }
                }

                return;

            case 'calls':
                $business = $this->businessByPhone($value['metadata']['phone_number_id'] ?? null) ?? $this->businessByWaba($wabaId);
                if ($business) {
                    Tenant::set($business->id);
                    app(CallService::class)->handleWebhook($business, $value);
                }

                return;

            case 'message_template_status_update':
            case 'template_category_update':
            case 'message_template_quality_update':
                if ($business = $this->businessByWaba($wabaId)) {
                    Tenant::set($business->id);
                    $this->handleTemplateUpdate($business, $field, $value);
                }

                return;

            case 'account_update':
            case 'phone_number_quality_update':
            case 'phone_number_name_update':
            case 'account_review_update':
                $business = $this->businessByWaba($wabaId) ?? $this->businessByPhone($value['phone_number_id'] ?? null);
                if ($business) {
                    Tenant::set($business->id);
                    $this->handleAccountUpdate($business, $field, $value);
                }

                return;

            case 'user_preferences':
                if ($business = $this->businessByPhone($value['metadata']['phone_number_id'] ?? null) ?? $this->businessByWaba($wabaId)) {
                    Tenant::set($business->id);
                    foreach ($value['user_preferences'] ?? [] as $pref) {
                        if (($pref['category'] ?? null) === 'marketing_messages' && ! empty($pref['wa_id'])) {
                            Contact::where('wa_id', preg_replace('/\D/', '', $pref['wa_id']))
                                ->update(['allow_campaign' => ($pref['value'] ?? '') !== 'stop']);
                        }
                    }
                }

                return;

            default:
                if (str_starts_with($field, 'group_')) {
                    $business = $this->businessByPhone($value['metadata']['phone_number_id'] ?? null) ?? $this->businessByWaba($wabaId);
                    if ($business) {
                        Tenant::set($business->id);
                        app(GroupService::class)->handleWebhookField($business, $field, $value);
                    }

                    return;
                }
                Log::info('Unhandled WhatsApp webhook field', ['field' => $field]);
        }
    }

    // ── Inbound messages ─────────────────────────────────────────────────────

    public function handleInbound(Business $business, array $msg, ?string $profileName): ?Message
    {
        $wamid = (string) ($msg['id'] ?? '');
        if ($wamid === '' || Message::where('wamid', $wamid)->exists()) {
            return null; // duplicate delivery
        }
        if (! empty($msg['group_id'])) {
            app(GroupService::class)->handleInboundMessage($business, $msg, $profileName);

            return null;
        }
        $type = (string) ($msg['type'] ?? 'unknown');
        $from = preg_replace('/\D/', '', (string) ($msg['from'] ?? ''));
        if ($from === '') {
            return null;
        }
        $at = isset($msg['timestamp']) ? Carbon::createFromTimestamp((int) $msg['timestamp']) : now();

        [$contact] = $this->contacts->findOrCreateInbound($business->id, $from, $profileName);

        if ($type === 'reaction') {
            $this->applyReaction($contact, $msg['reaction'] ?? []);

            return null;
        }
        if ($type === 'interactive' && ($msg['interactive']['type'] ?? null) === 'call_permission_reply') {
            app(CallService::class)->handlePermissionReply($business, $contact, $msg['interactive']['call_permission_reply'] ?? []);
        }

        [$conversation, $isNew] = $this->conversations->openForInbound($contact);
        [$attrs, $payload] = $this->mapInbound($business, $type, $msg);

        if (! empty($msg['context']['id'])) {
            $replyTo = Message::where('conversation_id', $conversation->id)->where('wamid', $msg['context']['id'])->value('id');
            $attrs['reply_to_wamid'] = $msg['context']['id'];
            if ($replyTo) {
                $payload['reply_to_id'] = $replyTo;
            }
            if (! empty($msg['context']['referred_product'])) {
                $payload['referred_product'] = $msg['context']['referred_product'];
            }
        }
        if (! empty($msg['referral'])) {
            $payload['referral'] = $msg['referral']; // click-to-WhatsApp ad
        }

        $message = new Message(array_merge([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'wamid' => $wamid,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'status' => 'received',
            'payload' => $payload ?: null,
        ], $attrs));
        $message->created_at = $at;
        $message->save();

        $conversation->forceFill([
            'unread_count' => $conversation->unread_count + 1,
            'last_message_at' => $at,
            'last_message_preview' => MessageFormatter::preview($message->type, $message->text),
        ])->save();
        $this->conversations->recordInbound($conversation, $at);
        $contact->forceFill(['last_message_at' => $at])->saveQuietly();

        Realtime::emit(new MessageCreated($business->id, [
            'conversation_id' => $conversation->id,
            'message' => $this->formatter->formatOne($message),
        ]));
        $this->conversations->broadcast($conversation);

        $this->notifyInbound($business, $conversation->fresh(), $contact, $message, $isNew);

        InboundMessageReceived::dispatch($message);

        try {
            app(BusinessHoursService::class)->maybeSendAwayMessage($conversation->fresh(), $message);
        } catch (\Throwable $e) {
            Log::warning('Away message failed', ['error' => $e->getMessage()]);
        }

        return $message;
    }

    /** @return array{0: array, 1: array} [message attributes, payload] */
    private function mapInbound(Business $business, string $type, array $msg): array
    {
        $payload = [];
        switch ($type) {
            case 'text':
                return [['type' => 'text', 'text' => $msg['text']['body'] ?? ''], $payload];

            case 'image':
            case 'video':
            case 'audio':
            case 'document':
            case 'sticker':
                $media = $msg[$type] ?? [];
                $upload = null;
                if (! empty($media['id'])) {
                    $upload = MediaUpload::create([
                        'business_id' => $business->id,
                        'disk' => 'meta',
                        'path' => 'meta://media/'.$media['id'],
                        'original_name' => $media['filename'] ?? null,
                        'mime_type' => $media['mime_type'] ?? null,
                        'media_type' => $type,
                        'size' => 0,
                        'meta_media_id' => $media['id'],
                    ]);
                }
                if (! empty($media['voice'])) {
                    $payload['voice'] = true;
                }

                return [['type' => $type, 'text' => $media['caption'] ?? null, 'media_id' => $upload?->id], $payload];

            case 'location':
                $payload['location'] = $msg['location'] ?? [];

                return [['type' => 'location', 'text' => $msg['location']['name'] ?? $msg['location']['address'] ?? null], $payload];

            case 'contacts':
                $payload['contacts'] = $msg['contacts'] ?? [];
                $names = collect($msg['contacts'] ?? [])->map(fn ($c) => $c['name']['formatted_name'] ?? null)->filter()->implode(', ');

                return [['type' => 'contacts', 'text' => $names ?: null], $payload];

            case 'interactive':
                $i = $msg['interactive'] ?? [];
                $reply = $i['button_reply'] ?? $i['list_reply'] ?? null;
                if ($reply) {
                    $payload['interactive'] = ['type' => $i['type'] ?? null, 'reply' => $reply];
                    $payload['button_reply'] = $reply;

                    return [['type' => 'interactive', 'text' => $reply['title'] ?? null], $payload];
                }
                if (isset($i['nfm_reply'])) {
                    $response = json_decode((string) ($i['nfm_reply']['response_json'] ?? ''), true);
                    $payload['interactive'] = ['type' => 'nfm_reply', 'flow_response' => $response ?? $i['nfm_reply']];

                    return [['type' => 'interactive', 'text' => $i['nfm_reply']['body'] ?? 'Form submitted'], $payload];
                }
                $payload['interactive'] = $i;

                return [['type' => 'interactive', 'text' => null], $payload];

            case 'button':
                $payload['button'] = $msg['button'] ?? [];

                return [['type' => 'button', 'text' => $msg['button']['text'] ?? null], $payload];

            case 'order':
                $payload['order'] = $msg['order'] ?? [];
                $count = count($msg['order']['product_items'] ?? []);

                return [['type' => 'order', 'text' => $msg['order']['text'] ?? ($count.' item'.($count === 1 ? '' : 's').' ordered')], $payload];

            case 'system':
                $payload['system'] = $msg['system'] ?? [];

                return [['type' => 'system', 'text' => $msg['system']['body'] ?? null], $payload];

            default:
                $payload['unsupported'] = $msg['errors'] ?? $msg[$type] ?? true;

                return [['type' => 'unsupported', 'text' => $msg['errors'][0]['title'] ?? 'Unsupported message type'], $payload];
        }
    }

    private function applyReaction(Contact $contact, array $reaction): void
    {
        $target = Message::where('wamid', $reaction['message_id'] ?? '')->first();
        if (! $target) {
            return;
        }
        $emoji = (string) ($reaction['emoji'] ?? '');
        $reactions = collect($target->reactions ?? [])->reject(fn ($r) => ($r['by'] ?? null) === 'contact')->values()->all();
        if ($emoji !== '') {
            $reactions[] = ['emoji' => $emoji, 'by' => 'contact', 'contact_id' => $contact->id, 'at' => now()->toIso8601String()];
        }
        $target->update(['reactions' => $reactions ?: null]);
        Realtime::emit(new MessageStatusChanged($target->business_id, [
            'conversation_id' => $target->conversation_id,
            'message_id' => $target->id,
            'reactions' => $reactions,
            'message' => $this->formatter->formatOne($target),
        ]));
    }

    private function notifyInbound(Business $business, Conversation $c, Contact $contact, Message $message, bool $isNew): void
    {
        $title = $isNew ? 'New chat from '.($contact->name ?: '+'.$contact->wa_id) : 'New message from '.($contact->name ?: '+'.$contact->wa_id);
        $data = ['conversation_id' => $c->id, 'message_id' => $message->id, 'event' => $isNew ? 'chat_initiated' : 'msg_received'];

        if ($c->assignee_id) {
            $recipients = [$c->assignee_id];
        } else {
            $teamIds = $c->teams()->pluck('teams.id')->all() ?: array_filter([$c->team_id]);
            $recipients = $teamIds ? TeamUser::whereIn('team_id', $teamIds)->pluck('user_id')->unique()->values()->all() : [];
            if (! $recipients) {
                if ($c->is_bot_active && ! $isNew) {
                    return; // the bot is handling it; agents see it in the inbox
                }
                $recipients = BusinessUser::where('business_id', $business->id)->where('is_active', true)->whereNotNull('accepted_at')->pluck('user_id')->all();
            }
        }
        if ($recipients) {
            $this->notifications->notify($business->id, $recipients, 'conversation', $title, MessageFormatter::preview($message->type, $message->text), $data);
        }
    }

    /** Coexistence: messages the business sent from the WhatsApp Business app are mirrored into the inbox. */
    private function handleEcho(Business $business, array $echo): void
    {
        $wamid = (string) ($echo['id'] ?? '');
        $to = preg_replace('/\D/', '', (string) ($echo['to'] ?? ''));
        if ($wamid === '' || $to === '' || Message::where('wamid', $wamid)->exists()) {
            return;
        }
        [$contact] = $this->contacts->findOrCreateInbound($business->id, $to, null);
        $conversation = $this->conversations->findOrCreateForContact($contact);
        $type = (string) ($echo['type'] ?? 'text');
        [$attrs, $payload] = $this->mapInbound($business, $type, $echo);
        $payload['echo'] = true;
        $at = isset($echo['timestamp']) ? Carbon::createFromTimestamp((int) $echo['timestamp']) : now();

        $message = new Message(array_merge([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'wamid' => $wamid,
            'direction' => 'outbound',
            'sender_type' => 'user',
            'status' => 'sent',
            'sent_at' => $at,
            'payload' => $payload,
        ], $attrs));
        $message->created_at = $at;
        $message->save();
        $conversation->forceFill(['last_message_at' => $at, 'last_message_preview' => MessageFormatter::preview($message->type, $message->text)])->save();
        Realtime::emit(new MessageCreated($business->id, ['conversation_id' => $conversation->id, 'message' => $this->formatter->formatOne($message)]));
        $this->conversations->broadcast($conversation);
    }

    // ── Statuses ─────────────────────────────────────────────────────────────

    public function handleStatus(Business $business, array $s): void
    {
        if (($s['type'] ?? null) === 'call') {
            app(CallService::class)->handleWebhook($business, ['statuses' => [$s]]);

            return;
        }
        $wamid = (string) ($s['id'] ?? '');
        $status = strtolower((string) ($s['status'] ?? ''));
        if ($wamid === '' || ! in_array($status, ['sent', 'delivered', 'read', 'failed'], true)) {
            return;
        }
        $message = Message::where('wamid', $wamid)->first();
        if (! $message) {
            app(GroupService::class)->handleStatus($business, $s);

            return;
        }
        $at = isset($s['timestamp']) ? Carbon::createFromTimestamp((int) $s['timestamp']) : now();
        $rank = Message::STATUS_RANK;
        $current = $message->status;

        if ($status === 'failed') {
            if (in_array($current, ['delivered', 'read', 'failed'], true)) {
                return;
            }
            $error = $s['errors'][0] ?? [];
            $message->forceFill([
                'status' => 'failed',
                'error_code' => isset($error['code']) ? (string) $error['code'] : 'FAILED',
                'error_message' => $error['error_data']['details'] ?? $error['message'] ?? $error['title'] ?? 'Message failed to deliver.',
            ]);
        } else {
            if ($current !== 'failed' && ($rank[$current] ?? -1) >= $rank[$status]) {
                return; // forward-only (statuses can arrive out of order)
            }
            $fill = ['status' => $status];
            if ($status === 'read') {
                $fill['read_at'] = $message->read_at ?? $at;
                $fill['delivered_at'] = $message->delivered_at ?? $at;
            } elseif ($status === 'delivered') {
                $fill['delivered_at'] = $message->delivered_at ?? $at;
            }
            $fill['sent_at'] = $message->sent_at ?? $at;
            if ($current === 'failed') {
                $fill['error_code'] = null;
                $fill['error_message'] = null;
            }
            $message->forceFill($fill);
        }
        if (! empty($s['pricing']) || ! empty($s['conversation'])) {
            $message->payload = array_merge($message->payload ?? [], array_filter([
                'pricing' => $s['pricing'] ?? null,
                'meta_conversation' => $s['conversation'] ?? null,
            ]));
        }
        $message->save();

        Realtime::emit(new MessageStatusChanged($business->id, [
            'conversation_id' => $message->conversation_id,
            'message_id' => $message->id,
            'wamid' => $message->wamid,
            'status' => $status,
            'error' => $message->error_code ? ['code' => $message->error_code, 'message' => (string) $message->error_message] : null,
            'at' => $at->toIso8601String(),
        ]));
        MessageStatusUpdated::dispatch($message, $status);
    }

    // ── Templates & account ──────────────────────────────────────────────────

    private function handleTemplateUpdate(Business $business, string $field, array $v): void
    {
        $metaId = (string) ($v['message_template_id'] ?? '');
        $query = MessageTemplate::query();
        $template = $metaId !== '' ? (clone $query)->where('meta_template_id', $metaId)->first() : null;
        if (! $template && ! empty($v['message_template_name'])) {
            $template = (clone $query)->where('name', $v['message_template_name'])
                ->when(! empty($v['message_template_language']), fn ($q) => $q->where('language', $v['message_template_language']))->first();
        }
        if (! $template) {
            return;
        }

        if ($field === 'message_template_status_update') {
            $status = strtoupper((string) ($v['event'] ?? ''));
            $status = match ($status) {
                'PENDING_DELETION' => 'DISABLED',
                'FLAGGED' => 'PAUSED',
                'REINSTATED' => 'APPROVED',
                default => $status,
            };
            if ($status === '') {
                return;
            }
            $reason = $v['reason'] ?? null;
            $template->update([
                'status' => $status,
                'rejected_reason' => in_array($status, ['REJECTED', 'PAUSED', 'DISABLED'], true) && $reason && $reason !== 'NONE' ? mb_substr((string) $reason, 0, 255) : null,
                'meta_template_id' => $template->meta_template_id ?: ($metaId ?: null),
            ]);
            $this->notifyTemplateManagers($business, 'Template "'.$template->name.'" is now '.strtolower($status),
                $reason && $reason !== 'NONE' ? 'Reason: '.$reason : null, ['template_id' => $template->id]);
        } elseif ($field === 'template_category_update') {
            $category = strtoupper((string) ($v['new_category'] ?? $v['correct_category'] ?? ''));
            if (in_array($category, ['MARKETING', 'UTILITY', 'AUTHENTICATION'], true)) {
                $template->update(['category' => $category]);
                $this->notifyTemplateManagers($business, 'Template "'.$template->name.'" was re-categorised as '.$category, null, ['template_id' => $template->id]);
            }
        } else {
            $this->notifyTemplateManagers($business, 'Template "'.$template->name.'" quality: '.strtolower((string) ($v['new_quality_score'] ?? 'updated')), null, ['template_id' => $template->id]);
        }
    }

    private function handleAccountUpdate(Business $business, string $field, array $v): void
    {
        $event = strtoupper((string) ($v['event'] ?? $v['decision'] ?? ''));
        $updates = [];
        $title = null;

        if ($field === 'phone_number_quality_update') {
            if (! empty($v['current_limit'])) {
                $updates['messaging_limit_tier'] = $v['current_limit'];
            }
            $updates['quality_rating'] = match ($event) {
                'FLAGGED' => 'RED',
                'UNFLAGGED' => 'GREEN',
                default => $business->quality_rating,
            };
            $title = 'WhatsApp number quality update: '.strtolower($event ?: 'updated');
        } elseif ($field === 'phone_number_name_update') {
            if ($event === 'APPROVED' && ! empty($v['requested_verified_name'])) {
                $updates['display_name'] = $v['requested_verified_name'];
            }
            $title = 'Display name request '.strtolower($event ?: 'updated');
        } elseif ($field === 'account_review_update') {
            $title = 'WhatsApp account review: '.strtolower($event ?: 'updated');
        } else {
            switch ($event) {
                case 'PARTNER_REMOVED':
                case 'ACCOUNT_DELETED':
                    $updates += ['channel_status' => 'disconnected', 'disconnected_at' => now()];
                    break;
                case 'DISABLED_UPDATE':
                case 'ACCOUNT_RESTRICTION':
                case 'ACCOUNT_VIOLATION':
                    $updates['channel_status'] = 'restricted';
                    break;
                case 'ACCOUNT_RESTRICTION_LIFTED':
                case 'VERIFIED_ACCOUNT':
                    if ($business->channel_status === 'restricted') {
                        $updates['channel_status'] = 'connected';
                    }
                    break;
            }
            $title = 'WhatsApp account update: '.strtolower(str_replace('_', ' ', $event ?: 'updated'));
        }

        if ($updates) {
            $business->update($updates);
        }
        if ($title && $business->owner_user_id) {
            $this->notifications->notify($business->id, [$business->owner_user_id], 'system', $title,
                $v['violation_info']['violation_type'] ?? $v['ban_info']['waba_ban_state'] ?? $v['reason'] ?? null, ['event' => null]);
        }
    }

    private function notifyTemplateManagers(Business $business, string $title, ?string $body, array $data): void
    {
        $ids = BusinessUser::where('business_id', $business->id)->where('is_active', true)->whereNotNull('accepted_at')->get()
            ->filter(fn ($m) => array_intersect((array) $m->roles, ['owner', 'administrator', 'template_manager']))
            ->pluck('user_id')->values()->all();
        if ($ids) {
            $this->notifications->notify($business->id, $ids, 'template', $title, $body, $data + ['link' => '/templates']);
        }
    }

    private function businessByPhone(?string $phoneNumberId): ?Business
    {
        return $phoneNumberId ? Business::where('phone_number_id', $phoneNumberId)->orderByDesc('connected_at')->first() : null;
    }

    private function businessByWaba(?string $wabaId): ?Business
    {
        return $wabaId ? Business::where('waba_id', $wabaId)->orderByDesc('connected_at')->first() : null;
    }
}
