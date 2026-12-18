<?php

namespace App\Services\Inbox;

use App\Events\Realtime\MessageCreated;
use App\Events\Realtime\MessageStatusChanged;
use App\Exceptions\WhatsAppException;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\MediaUpload;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\TeamInboxSetting;
use App\Models\User;
use App\Services\Campaigns\TrackedLinkService;
use App\Services\Channels\ChannelSender;
use App\Services\WhatsApp\WhatsAppCloudService;
use App\Support\Realtime;
use App\Support\Tenant;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * The single outbound path for every module (inbox, bot, campaigns, sequences, public API): WhatsApp here, every other
 * channel through ChannelSender.
 * Persists the Message (pending → sent | failed), updates the conversation preview/timestamps and
 * broadcasts. Never throws for Meta/business-rule errors: the returned Message carries status=failed
 * with error_code/error_message instead.
 */
class OutboundMessageService
{
    public const MEDIA_TYPES = ['image', 'video', 'audio', 'document', 'sticker'];

    /** error codes for local pre-send checks (Meta codes are numeric). */
    public const ERR_NOT_CONNECTED = 'NOT_CONNECTED';

    public const ERR_BLOCKED = 'CONTACT_BLOCKED';

    public const ERR_WINDOW = '131047';

    public const ERR_NO_NUMBER = 'NO_NUMBER';

    public const ERR_WHATSAPP_ONLY = 'WHATSAPP_ONLY';

    public const ERR_SWITCHED_OFF = 'SWITCHED_OFF';

    public function __construct(
        private WhatsAppCloudService $cloud,
        private MessageFormatter $formatter,
    ) {}

    /** @param  array  $extra  reply_to_id, client_message_id, preview_url(bool), payload(array) */
    public function sendText(Conversation $c, string $body, ?User $sender, string $senderType = 'user', array $extra = []): Message
    {
        // Settings › Inbox › "Sign my replies with my name": the customer sees "*Name*:" above the text.
        $wire = self::signedBody($body, $sender, $senderType, $c->business_id);

        return $this->dispatch($c, [
            'type' => 'text',
            'text' => $body,
        ], $sender, $senderType, $extra, true, function (Business $b, string $to, ?string $replyWamid) use ($wire) {
            return $this->cloud->sendText($b, $to, $wire, $replyWamid);
        });
    }

    /** Prefixes a team member's reply with their name when they turned on show_agent_name. */
    public static function signedBody(string $body, ?User $sender, string $senderType, ?string $businessId = null): string
    {
        $businessId ??= Tenant::id();
        if ($senderType !== 'user' || ! $sender || ! $businessId || trim((string) $sender->name) === '') {
            return $body;
        }
        $on = TeamInboxSetting::withoutGlobalScope('business')
            ->where('business_id', $businessId)->where('user_id', $sender->id)->value('show_agent_name');

        return $on ? '*'.trim($sender->name)."*:\n".$body : $body;
    }

    /**
     * @param  array  $components  Meta send components (body/header/button parameters)
     */
    public function sendTemplate(Conversation $c, MessageTemplate $t, array $components, ?User $sender, string $senderType = 'user'): Message
    {
        if ($t->exists && $t->click_tracking_enabled) {
            try {
                $components = app(TrackedLinkService::class)->applyClickTracking($t, $components);
            } catch (\Throwable $e) {
                Log::warning('Click tracking skipped', ['template_id' => $t->id, 'error' => $e->getMessage()]);
            }
        }

        $body = self::renderTemplateBody($t, $components);

        return $this->dispatch($c, [
            'type' => 'template',
            'text' => $body,
            'template_id' => $t->exists ? $t->id : null,
            'payload' => ['template' => [
                'name' => $t->name,
                'language' => $t->language,
                'body' => $body,
                'variables' => self::bodyVariables($components),
                'components' => $components,
            ]],
        ], $sender, $senderType, [], false, function (Business $b, string $to) use ($t, $components) {
            if ($t->exists && $t->status && ! $t->isApproved()) {
                throw new WhatsAppException('Template "'.$t->name.'" is not approved (status '.$t->status.').', 132001, 422);
            }

            return $this->cloud->sendTemplate($b, $to, $t->name, $t->language, $components);
        });
    }

    /**
     * @param  MediaUpload|string  $media  a stored upload, a public https URL or a Meta media id
     * @param  array  $extra  reply_to_id, client_message_id, filename
     */
    public function sendMedia(Conversation $c, string $type, MediaUpload|string $media, ?string $caption, ?User $sender, string $senderType = 'user', array $extra = []): Message
    {
        if (! in_array($type, self::MEDIA_TYPES, true)) {
            throw new \InvalidArgumentException('Unsupported media type: '.$type);
        }
        $upload = $media instanceof MediaUpload ? $media : null;
        $filename = $extra['filename'] ?? $upload?->original_name;
        $caption = in_array($type, ['audio', 'sticker'], true) ? null : (($caption = trim((string) $caption)) !== '' ? $caption : null);

        return $this->dispatch($c, [
            'type' => $type,
            'text' => $caption,
            'media_id' => $upload?->id,
            'payload' => $upload ? null : ['media' => ['link' => $media, 'file_name' => $filename]],
        ], $sender, $senderType, $extra, true, function (Business $b, string $to) use ($type, $media, $upload, $caption, $filename) {
            $ref = $upload ? $this->metaReference($b, $upload) : $media;

            return $this->cloud->sendMedia($b, $to, $type, $ref, $caption, $type === 'document' ? $filename : null);
        });
    }

    public function sendInteractive(Conversation $c, array $interactive, ?User $sender, string $senderType = 'bot'): Message
    {
        return $this->dispatch($c, [
            'type' => 'interactive',
            'text' => $interactive['body']['text'] ?? null,
            'payload' => ['interactive' => $interactive],
        ], $sender, $senderType, [], true, fn (Business $b, string $to) => $this->cloud->sendInteractive($b, $to, $interactive));
    }

    /** Location pin (agent "share location"). */
    public function sendLocation(Conversation $c, array $location, ?User $sender, string $senderType = 'user', array $extra = []): Message
    {
        $loc = array_filter([
            'latitude' => (float) $location['latitude'],
            'longitude' => (float) $location['longitude'],
            'name' => $location['name'] ?? null,
            'address' => $location['address'] ?? null,
        ], fn ($v) => $v !== null);

        return $this->dispatch($c, [
            'type' => 'location',
            'text' => $loc['name'] ?? null,
            'payload' => ['location' => $loc],
        ], $sender, $senderType, $extra, true, function (Business $b, string $to, ?string $replyWamid) use ($loc) {
            $payload = ['type' => 'location', 'location' => $loc];
            if ($replyWamid) {
                $payload['context'] = ['message_id' => $replyWamid];
            }

            return $this->sendRaw($b, $to, $payload);
        });
    }

    /**
     * Reacts to a message (empty emoji removes the reaction). Updates the target's reactions in place.
     *
     * @throws WhatsAppException when Meta rejects the reaction
     */
    public function react(Message $target, string $emoji, ?User $sender): Message
    {
        $conversation = $target->conversation()->with('contact')->firstOrFail();
        if (! $conversation->isWhatsapp()) {
            throw new WhatsAppException('Reactions are only available in WhatsApp chats.', null, 422);
        }
        $business = Business::findOrFail($conversation->business_id);
        if (! $target->wamid) {
            throw new WhatsAppException('This message has no WhatsApp id yet and cannot be reacted to.', null, 422);
        }
        $this->cloud->sendReaction($business, $conversation->contact->wa_id, $target->wamid, $emoji);

        $reactions = collect($target->reactions ?? [])->reject(fn ($r) => ($r['by'] ?? null) === 'business')->values()->all();
        if ($emoji !== '') {
            $reactions[] = ['emoji' => $emoji, 'by' => 'business', 'user_id' => $sender?->id, 'at' => now()->toIso8601String()];
        }
        $target->update(['reactions' => $reactions ?: null]);
        Realtime::emit(new MessageStatusChanged($target->business_id, [
            'conversation_id' => $target->conversation_id,
            'message_id' => $target->id,
            'reactions' => $reactions,
            'message' => $this->formatter->formatOne($target),
        ]));

        return $target;
    }

    /** Re-sends a failed outbound message as a new attempt on the same row. */
    public function retry(Message $m, ?User $sender): Message
    {
        if ($m->direction !== 'outbound' || $m->status !== 'failed') {
            throw new \InvalidArgumentException('Only failed outbound messages can be retried.');
        }
        $c = Conversation::with('contact')->findOrFail($m->conversation_id);
        $payload = $m->payload ?? [];
        $m->update(['status' => 'pending', 'error_code' => null, 'error_message' => null]);

        $send = match (true) {
            $m->type === 'text' => fn (Business $b, string $to, ?string $r) => $this->cloud->sendText($b, $to, (string) $m->text, $r),
            $m->type === 'template' => function (Business $b, string $to) use ($m, $payload) {
                return $this->cloud->sendTemplate($b, $to, $payload['template']['name'] ?? $m->template?->name, $payload['template']['language'] ?? $m->template?->language ?? 'en', $payload['template']['components'] ?? []);
            },
            $m->type === 'interactive' => fn (Business $b, string $to) => $this->cloud->sendInteractive($b, $to, $payload['interactive'] ?? []),
            $m->type === 'location' => fn (Business $b, string $to) => $this->sendRaw($b, $to, ['type' => 'location', 'location' => $payload['location'] ?? []]),
            in_array($m->type, self::MEDIA_TYPES, true) => function (Business $b, string $to) use ($m, $payload) {
                $ref = $m->media ? $this->metaReference($b, $m->media) : ($payload['media']['link'] ?? '');
                $caption = in_array($m->type, ['audio', 'sticker'], true) ? null : $m->text;

                return $this->cloud->sendMedia($b, $to, $m->type, $ref, $caption, $m->type === 'document' ? ($m->media?->original_name ?? $payload['media']['file_name'] ?? null) : null);
            },
            default => throw new \InvalidArgumentException('Messages of type '.$m->type.' cannot be retried.'),
        };

        return $this->attempt($c, $m, $sender, $m->type !== 'template', $send);
    }

    // ── internals ────────────────────────────────────────────────────────────

    private function dispatch(Conversation $c, array $attrs, ?User $sender, string $senderType, array $extra, bool $needsWindow, callable $send): Message
    {
        return Tenant::run($c->business_id, function () use ($c, $attrs, $sender, $senderType, $extra, $needsWindow, $send) {
            $clientId = isset($extra['client_message_id']) ? mb_substr((string) $extra['client_message_id'], 0, 64) : null;
            if ($clientId && ($existing = Message::where('client_message_id', $clientId)->first())) {
                return $existing; // idempotent retry from the UI
            }

            $payload = array_merge($attrs['payload'] ?? [], $extra['payload'] ?? []);
            $replyWamid = null;
            if (! empty($extra['reply_to_id'])) {
                $replyTo = Message::where('conversation_id', $c->id)->where('id', $extra['reply_to_id'])->first();
                if ($replyTo) {
                    $payload['reply_to_id'] = $replyTo->id;
                    $replyWamid = $replyTo->wamid;
                }
            }

            $message = Message::create([
                'business_id' => $c->business_id,
                'conversation_id' => $c->id,
                'direction' => 'outbound',
                'type' => $attrs['type'],
                'text' => $attrs['text'] ?? null,
                'media_id' => $attrs['media_id'] ?? null,
                'template_id' => $attrs['template_id'] ?? null,
                'payload' => $payload ?: null,
                'reply_to_wamid' => $replyWamid,
                'client_message_id' => $clientId,
                'sender_id' => $sender?->id,
                'sender_type' => $senderType,
                'status' => 'pending',
            ]);

            return $this->attempt($c, $message, $sender, $needsWindow, $send);
        });
    }

    private function attempt(Conversation $c, Message $message, ?User $sender, bool $needsWindow, callable $send): Message
    {
        $c->loadMissing('contact');
        $business = Business::find($c->business_id);
        $error = $c->isWhatsapp() ? $this->precheck($business, $c, $needsWindow) : $this->precheckChannel($c, $message);

        if ($error === null) {
            try {
                $result = $c->isWhatsapp() ? $send($business, $c->contact->wa_id, $message->reply_to_wamid) : app(ChannelSender::class)->deliver($c, $message, $sender);
                $message->forceFill(['wamid' => $result['wamid'] ?? null, 'status' => 'sent', 'sent_at' => now(), 'error_code' => null, 'error_message' => null])->save();
            } catch (WhatsAppException $e) {
                $error = [$e->metaCode ? (string) $e->metaCode : 'SEND_FAILED', $e->getMessage()];
            } catch (\Throwable $e) {
                Log::warning('Outbound send failed', ['message_id' => $message->id, 'channel' => $c->channel, 'error' => $e->getMessage()]);
                $error = ['SEND_FAILED', $c->isWhatsapp() ? 'Could not reach WhatsApp: '.$e->getMessage() : 'The message could not be sent. Try again.'];
            }
        }

        if ($error !== null) {
            $message->forceFill(['status' => 'failed', 'error_code' => mb_substr($error[0], 0, 32), 'error_message' => $error[1]])->save();
        }

        $this->touchConversation($c, $message, $sender);
        Realtime::emit(new MessageCreated($c->business_id, [
            'conversation_id' => $c->id,
            'message' => $this->formatter->formatOne($message),
        ]));
        app(ConversationService::class)->broadcast($c);

        return $message;
    }

    /** @return array{0: string, 1: string}|null [code, message] */
    private function precheckChannel(Conversation $c, Message $message): ?array
    {
        if ($c->contact?->is_blocked) {
            return [self::ERR_BLOCKED, 'This contact is blocked. Unblock them to send messages.'];
        }
        $kind = $message->payload['interactive']['type'] ?? null;
        if ($message->type === 'template' || ($kind && ! in_array($kind, ['button', 'list'], true))) {
            return [self::ERR_WHATSAPP_ONLY, 'WhatsApp templates, forms and product cards can\'t be shown in this chat. They only work on WhatsApp.'];
        }
        if (! $c->isWindowOpen()) {
            return [self::ERR_WINDOW, (Conversation::CHANNELS[$c->channel] ?? 'This channel').' only allows answers for 24 hours after the customer\'s last message. Wait until they write again.'];
        }

        return null;
    }

    /** @return array{0: string, 1: string}|null [code, message] */
    private function precheck(?Business $business, Conversation $c, bool $needsWindow): ?array
    {
        if (! $business || ! $business->phone_number_id || ! $business->access_token) {
            return [self::ERR_NOT_CONNECTED, 'WhatsApp is not connected for this business. Connect a WhatsApp Business Account first.'];
        }
        if (! $business->isWhatsappEnabled()) {
            return [self::ERR_SWITCHED_OFF, WhatsAppCloudService::SWITCHED_OFF_MESSAGE];
        }
        if (! $c->contact?->wa_id) {
            return [self::ERR_NO_NUMBER, 'This contact has no WhatsApp number.'];
        }
        if ($c->contact->is_blocked) {
            return [self::ERR_BLOCKED, 'This contact is blocked. Unblock them to send messages.'];
        }
        if ($needsWindow && ! $c->isWindowOpen()) {
            return [self::ERR_WINDOW, 'The 24-hour customer service window is closed. Send an approved template to re-open the conversation.'];
        }

        return null;
    }

    private function touchConversation(Conversation $c, Message $message, ?User $sender): void
    {
        $updates = [
            'last_message_at' => $message->created_at ?? now(),
            'last_message_preview' => MessageFormatter::preview($message->type, $message->text),
        ];
        if ($sender && $message->sender_type === 'user' && $message->status !== 'failed' && ! $c->first_response_at && $c->last_inbound_at) {
            $updates['first_response_at'] = now();
            $updates['first_response_by'] = $sender->id;
        }
        $c->forceFill($updates)->save();
        $c->contact?->forceFill(['last_message_at' => $updates['last_message_at']])->saveQuietly();
    }

    /** Ensures a stored upload is usable by Meta: its Meta media id, a public https link, or uploads the bytes. */
    private function metaReference(Business $b, MediaUpload $upload): string
    {
        if ($upload->meta_media_id) {
            return $upload->meta_media_id;
        }
        $url = $upload->publicUrl();
        if ($url && str_starts_with($url, 'https://') && ! preg_match('#^https://(localhost|127\.|10\.|192\.168\.)#', $url)) {
            return $url;
        }
        $contents = Storage::disk($upload->disk)->get($upload->path);
        if ($contents === null) {
            throw new WhatsAppException('The attached file is no longer available.', null, 422);
        }
        $id = $this->cloud->uploadMedia($b, $contents, (string) ($upload->mime_type ?: 'application/octet-stream'), (string) ($upload->original_name ?: basename($upload->path)));
        $upload->forceFill(['meta_media_id' => $id])->save();

        return $id;
    }

    private function sendRaw(Business $b, string $to, array $payload): array
    {
        $response = $this->cloud->graph($b, 'POST', $this->cloud->phoneNumberId($b).'/messages', array_merge([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => preg_replace('/\D+/', '', $to),
        ], $payload));

        return ['wamid' => $response['messages'][0]['id'] ?? null, 'response' => $response];
    }

    /** The template body with its {{n}} / {{name}} placeholders filled from the send components. */
    public static function renderTemplateBody(MessageTemplate $t, array $components): string
    {
        $body = collect($t->components ?? [])->first(fn ($c) => strtoupper($c['type'] ?? '') === 'BODY');
        $text = (string) ($body['text'] ?? '');
        $vars = self::bodyVariables($components);

        return preg_replace_callback('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', fn ($m) => array_key_exists($m[1], $vars) ? (string) $vars[$m[1]] : $m[0], $text);
    }

    /** @return array<string,string> body parameter values keyed "1","2",… or by parameter_name */
    public static function bodyVariables(array $components): array
    {
        $out = [];
        foreach ($components as $component) {
            if (strtolower($component['type'] ?? '') !== 'body') {
                continue;
            }
            foreach (array_values($component['parameters'] ?? []) as $i => $p) {
                $value = $p['text'] ?? ($p['currency']['fallback_value'] ?? ($p['date_time']['fallback_value'] ?? ''));
                $out[(string) ($p['parameter_name'] ?? ($i + 1))] = (string) $value;
            }
        }

        return $out;
    }
}
