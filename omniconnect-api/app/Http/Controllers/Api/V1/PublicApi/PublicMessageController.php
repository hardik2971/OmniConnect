<?php

namespace App\Http\Controllers\Api\V1\PublicApi;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\MediaUpload;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Services\Connectors\DomainEvents;
use App\Services\Connectors\PhoneNumber;
use App\Services\Inbox\ConversationService;
use App\Services\Inbox\OutboundMessageService;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** /public/messages — scopes messages:read / messages:send / media:read. */
class PublicMessageController extends PublicApiController
{
    public const MEDIA_TYPES = ['image', 'video', 'audio', 'document', 'sticker'];

    /** Public message shape (never exposes internal storage paths). */
    public static function sanitize(Message $m): array
    {
        return [
            'id' => $m->id,
            'conversation_id' => $m->conversation_id,
            'direction' => $m->direction === 'inbound' ? 'in' : 'out',
            'type' => $m->type,
            'text' => $m->text,
            'status' => $m->status,
            'error' => $m->error_code ? ['code' => $m->error_code, 'message' => (string) $m->error_message] : null,
            'sender_type' => $m->sender_type,
            'sender_id' => $m->sender_id,
            'template_id' => $m->template_id,
            'payload' => $m->payload,
            'wamid' => $m->wamid,
            'reply_to_wamid' => $m->reply_to_wamid,
            'media' => $m->media ? [
                'id' => $m->media->id,
                'mime_type' => $m->media->mime_type,
                'file_name' => $m->media->original_name,
                'size_bytes' => (int) $m->media->size,
            ] : null,
            'created_at' => $m->created_at,
            'sent_at' => $m->sent_at,
            'delivered_at' => $m->delivered_at,
            'read_at' => $m->read_at,
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'direction' => ['nullable', 'in:in,out,inbound,outbound'],
            'status' => ['nullable', 'in:queued,pending,sent,delivered,read,failed,received'],
            'from_date' => ['nullable', 'date'], 'to_date' => ['nullable', 'date'],
        ]);
        $q = Message::query()->with('media');
        if ($request->filled('conversation_id')) {
            if (! Str::isUuid($request->query('conversation_id')) || ! Conversation::query()->whereKey($request->query('conversation_id'))->exists()) {
                return ApiResponse::error('Conversation not found.', 404);
            }
            $q->where('conversation_id', $request->query('conversation_id'));
        }
        if ($request->filled('contact_id')) {
            if (! Str::isUuid($request->query('contact_id')) || ! Contact::query()->whereKey($request->query('contact_id'))->exists()) {
                return ApiResponse::error('Contact not found.', 404);
            }
            $q->whereIn('conversation_id', Conversation::query()->where('contact_id', $request->query('contact_id'))->select('id'));
        }
        if ($dir = $request->query('direction')) {
            $q->where('direction', in_array($dir, ['in', 'inbound'], true) ? 'inbound' : 'outbound');
        }
        if ($request->filled('type')) {
            $q->where('type', $request->query('type'));
        }
        if ($status = $request->query('status')) {
            $q->where('status', $status === 'queued' ? 'pending' : $status);
        }
        if ($request->filled('from_date')) {
            $q->where('created_at', '>=', Carbon::parse($request->query('from_date')));
        }
        if ($request->filled('to_date')) {
            $q->where('created_at', '<=', Carbon::parse($request->query('to_date')));
        }

        return ApiResponse::paginated($q->orderByDesc('created_at')->paginate($this->perPage($request)),
            'Messages fetched successfully.', fn (Message $m) => self::sanitize($m));
    }

    /** Streams a message's media (local disk) or redirects to its stored public URL. */
    public function media(string $messageId): Response
    {
        $m = Str::isUuid($messageId) ? Message::query()->with('media')->find($messageId) : null;
        $media = $m?->media;
        if (! $media) {
            return ApiResponse::error('Media not found.', 404);
        }
        $disk = Storage::disk($media->disk ?: 'public');
        if ($media->path && $disk->exists($media->path)) {
            return $disk->download($media->path, $media->original_name ?: basename($media->path),
                ['Content-Type' => $media->mime_type ?: 'application/octet-stream']);
        }
        if ($media->url && preg_match('#^https?://#', $media->url)) {
            return redirect()->away($media->url);
        }

        return ApiResponse::error('Media not found.', 404);
    }

    public function send(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:text,template,interactive,'.implode(',', self::MEDIA_TYPES)],
            'conversation_id' => ['nullable', 'string'],
            'contact_id' => ['nullable', 'string'],
            'phone' => ['nullable', 'string', 'regex:/^\+?[0-9]{6,15}$/'],
            'country_code' => ['nullable', 'string', 'regex:/^\+?[0-9]{1,4}$/'],
            'text' => ['nullable', 'string', 'max:4096'],
            'template_id' => ['nullable', 'string'],
            'template_name' => ['nullable', 'string'],
            'language' => ['nullable', 'string', 'max:10'],
            'parameters' => ['nullable', 'array'],
            'media_url' => ['nullable', 'string', 'max:2048'],
            'caption' => ['nullable', 'string', 'max:1024'],
            'filename' => ['nullable', 'string', 'max:255'],
            'mime_type' => ['nullable', 'string', 'max:128'],
            'interactive' => ['nullable', 'array'],
        ]);
        $type = $data['type'];
        $isMedia = in_array($type, self::MEDIA_TYPES, true);

        if ($type === 'text' && trim((string) ($data['text'] ?? '')) === '') {
            return ApiResponse::error('text is required for text messages.', 400);
        }
        if ($type === 'template') {
            $hasId = ! empty($data['template_id']);
            $hasName = ! empty($data['template_name']);
            if (! $hasId && ! $hasName) {
                return ApiResponse::error('template_id or template_name is required for template messages.', 400);
            }
            if ($hasId && $hasName) {
                return ApiResponse::error('Provide either template_id or template_name, not both.', 400);
            }
        }
        if ($isMedia && trim((string) ($data['media_url'] ?? '')) === '') {
            return ApiResponse::error("media_url is required for {$type} messages. Upload the file via POST /media first.", 400);
        }
        if ($type === 'interactive' && empty($data['interactive'])) {
            return ApiResponse::error('interactive is required for interactive messages.', 400);
        }

        [$conversation, $error, $status] = $this->resolveConversation($request, $data);
        if (! $conversation) {
            return ApiResponse::error($error, $status);
        }
        $actor = $this->actor($request);
        $outbound = app(OutboundMessageService::class);

        if ($type === 'template') {
            $template = ! empty($data['template_id'])
                ? (Str::isUuid($data['template_id']) ? MessageTemplate::query()->find($data['template_id']) : null)
                : MessageTemplate::query()->where('name', trim($data['template_name']))
                    ->when(! empty($data['language']), fn ($q) => $q->where('language', $data['language']))
                    ->orderByRaw("CASE WHEN status = 'APPROVED' THEN 0 ELSE 1 END")->first();
            if (! $template) {
                return ApiResponse::error(! empty($data['template_id']) ? 'Template not found.' : "Template \"{$data['template_name']}\" not found.", 404);
            }
            // WhatsApp only delivers approved templates (a PENDING one already at Meta is let through).
            $sendable = $template->status === 'APPROVED' || ($template->status === 'PENDING' && $template->meta_template_id);
            if (! $sendable) {
                return ApiResponse::error("Message template \"{$template->name}\" cannot be sent because its status is \"".strtolower($template->status).'", not "approved" — WhatsApp only delivers approved templates.', 400);
            }
            $message = $outbound->sendTemplate($conversation, $template, self::templateComponents((array) ($data['parameters'] ?? [])), $actor, 'api');
        } elseif ($type === 'text') {
            $message = $outbound->sendText($conversation, (string) $data['text'], $actor, 'api');
        } elseif ($type === 'interactive') {
            $message = $outbound->sendInteractive($conversation, $data['interactive'], $actor, 'api');
        } else {
            $message = $this->sendMedia($conversation, $type, $data, $actor);
        }

        $message->loadMissing('media');
        $payload = self::sanitize($message);
        if ($message->status === 'failed') {
            return ApiResponse::error($message->error_message ?: 'WhatsApp failed to send the message.', 400, ['data' => $payload]);
        }

        return ApiResponse::success($payload, 'Message sent.');
    }

    /**
     * Template `parameters` → Meta components. Accepts { body: [..], header: [..], buttons: [..] } (positional)
     * and/or named keys { first_name: "Asha" } (named body parameters).
     */
    public static function templateComponents(array $params): array
    {
        $text = fn ($v) => ['type' => 'text', 'text' => $v === null ? '' : (string) $v];
        $components = [];
        if (isset($params['header']) && is_array($params['header'])) {
            $components[] = ['type' => 'header', 'parameters' => array_map($text, array_values($params['header']))];
        }
        $body = isset($params['body']) && is_array($params['body']) ? array_map($text, array_values($params['body'])) : [];
        foreach ($params as $key => $value) {
            if (! in_array($key, ['header', 'body', 'buttons'], true) && ! is_array($value)) {
                $body[] = ['type' => 'text', 'parameter_name' => (string) $key, 'text' => (string) $value];
            }
        }
        if ($body) {
            $components[] = ['type' => 'body', 'parameters' => $body];
        }
        if (isset($params['buttons']) && is_array($params['buttons'])) {
            foreach (array_values($params['buttons']) as $i => $value) {
                $components[] = ['type' => 'button', 'sub_type' => 'url', 'index' => (string) $i, 'parameters' => [$text($value)]];
            }
        }

        return $components;
    }

    /** @return array{0: ?Conversation, 1: ?string, 2: int} */
    private function resolveConversation(Request $request, array $data): array
    {
        if (! empty($data['conversation_id'])) {
            $c = Str::isUuid($data['conversation_id']) ? Conversation::query()->find($data['conversation_id']) : null;

            return $c ? [$c, null, 200] : [null, 'Conversation not found.', 404];
        }
        if (! empty($data['contact_id'])) {
            $contact = Str::isUuid($data['contact_id']) ? Contact::query()->find($data['contact_id']) : null;

            return $contact ? [app(ConversationService::class)->findOrCreateForContact($contact), null, 200] : [null, 'Contact not found.', 404];
        }
        if (! empty($data['phone'])) {
            $resolved = PhoneNumber::resolve($data['phone'], $data['country_code'] ?? null);
            if (! $resolved) {
                return [null, 'phone is not a valid number. Include the country code, e.g. "+919876543210".', 400];
            }
            $contact = Contact::query()->where('wa_id', $resolved['wa_id'])->first();
            if (! $contact) {
                // Sending to an unknown number is how many contacts first appear — attribute it to the token.
                $contact = Contact::create([
                    'name' => '+'.$resolved['wa_id'], 'country_code' => $resolved['country_code'], 'phone' => $resolved['phone'],
                    'wa_id' => $resolved['wa_id'], 'source' => mb_substr('API: '.$this->token($request)->name, 0, 100),
                    'allow_campaign' => true, 'created_by' => $this->token($request)->created_by,
                ]);
                DomainEvents::contactCreated($contact);
            }

            return [app(ConversationService::class)->findOrCreateForContact($contact), null, 200];
        }

        return [null, 'Provide one of conversation_id, contact_id, or phone.', 400];
    }

    /** Media send through the inbox pipeline; a URL returned by POST /media is sent as that stored upload. */
    private function sendMedia(Conversation $conversation, string $type, array $data, ?User $actor): Message
    {
        $url = trim($data['media_url']);
        $media = MediaUpload::query()->where('url', $url)->first();

        return app(OutboundMessageService::class)->sendMedia(
            c: $conversation,
            type: $type,
            media: $media ?? $url,
            caption: $data['caption'] ?? null,
            sender: $actor,
            senderType: 'api',
            extra: array_filter(['filename' => $data['filename'] ?? null]),
        );
    }
}
