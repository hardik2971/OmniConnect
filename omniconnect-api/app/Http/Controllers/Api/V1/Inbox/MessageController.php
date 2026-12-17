<?php

namespace App\Http\Controllers\Api\V1\Inbox;

use App\Events\Realtime\MessageStatusChanged;
use App\Exceptions\WhatsAppException;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\MediaUpload;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Services\Inbox\ConversationService;
use App\Services\Inbox\MessageFormatter;
use App\Services\Inbox\OutboundMessageService;
use App\Services\Inbox\TemplateParams;
use App\Services\WhatsApp\WhatsAppCloudService;
use App\Support\ApiResponse;
use App\Support\Realtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Messages of a conversation. Mounted both as /conversations/{conversationId}/messages/* (front end) and
 * /messages/* with ?conversation_id / body conversation_id (contract).
 */
class MessageController extends Controller
{
    public const PIN_DURATIONS = ['24h' => 24, '7d' => 168, '30d' => 720];

    public function __construct(
        private OutboundMessageService $outbound,
        private MessageFormatter $formatter,
        private ConversationService $conversations,
    ) {}

    public function index(Request $request, ?string $conversationId = null): JsonResponse
    {
        $data = $request->validate([
            'conversation_id' => [$conversationId ? 'nullable' : 'required', 'uuid'],
            'before' => 'nullable|uuid',
            'after' => 'nullable|uuid',
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
        ]);
        $c = Conversation::accessibleBy($request->user())->findOrFail($conversationId ?? $data['conversation_id']);
        $q = Message::visibleIn($c);
        if (! empty($data['before']) && ($ref = Message::where('conversation_id', $c->id)->find($data['before']))) {
            $q->where('created_at', '<', $ref->createdAtExact());
        }
        if (! empty($data['after']) && ($ref = Message::where('conversation_id', $c->id)->find($data['after']))) {
            $q->where('created_at', '>', $ref->createdAtExact());
        }
        $page = $q->orderByDesc('created_at')->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 50));
        // Page 1 = newest messages; items are returned oldest → newest for rendering.
        $items = $this->formatter->formatMany(array_reverse($page->items()));

        return response()->json([
            'success' => true,
            'message' => 'OK',
            'data' => $items,
            'pagination' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'total_pages' => $page->lastPage(),
                'has_more' => $page->hasMorePages(),
            ],
        ]);
    }

    public function pins(Request $request, ?string $conversationId = null): JsonResponse
    {
        $id = $conversationId ?? $request->validate(['conversation_id' => 'required|uuid'])['conversation_id'];
        $c = Conversation::accessibleBy($request->user())->findOrFail($id);
        $rows = Message::visibleIn($c)->whereNotNull('pinned_at')->where('pin_expires_at', '>', now())->orderByDesc('pinned_at')->get();

        return ApiResponse::success($this->formatter->formatMany($rows));
    }

    public function store(Request $request, ?string $conversationId = null): JsonResponse
    {
        $data = $request->validate($this->sendRules($conversationId === null));
        $c = Conversation::with('contact')->accessibleBy($request->user())->findOrFail($conversationId ?? $data['conversation_id']);
        $message = $this->send($c, $data, $request);

        return $this->sent($message);
    }

    public function batch(Request $request, ?string $conversationId = null): JsonResponse
    {
        $request->validate([
            'conversation_id' => [$conversationId ? 'nullable' : 'required', 'uuid'],
            'messages' => 'required|array|min:1|max:10',
        ]);
        $c = Conversation::with('contact')->accessibleBy($request->user())->findOrFail($conversationId ?? $request->input('conversation_id'));
        $results = [];
        foreach ($request->input('messages') as $i => $item) {
            $v = validator(is_array($item) ? $item : [], $this->sendRules(false));
            if ($v->fails()) {
                throw ValidationException::withMessages(collect($v->errors()->toArray())->mapWithKeys(fn ($m, $k) => ["messages.$i.$k" => $m])->all());
            }
            $results[] = $this->formatter->formatOne($this->send($c, $v->validated(), $request, $i === 0));
        }

        return ApiResponse::created($results, count($results).' messages processed');
    }

    public function retry(Request $request, string $a, ?string $b = null): JsonResponse
    {
        $m = $this->message($a, $b);
        try {
            $m = $this->outbound->retry($m, $request->user());
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['message' => $e->getMessage()]);
        }

        return $this->sent($m);
    }

    public function react(Request $request, string $a, ?string $b = null): JsonResponse
    {
        $data = $request->validate(['emoji' => 'present|nullable|string|max:16']);
        $m = $this->message($a, $b);
        $this->outbound->react($m, (string) ($data['emoji'] ?? ''), $request->user());

        return ApiResponse::success($this->formatter->formatOne($m->fresh()), 'Reaction sent');
    }

    public function pin(Request $request, string $a, ?string $b = null): JsonResponse
    {
        $data = $request->validate(['duration' => ['nullable', Rule::in(array_keys(self::PIN_DURATIONS))]]);
        $m = $this->message($a, $b);
        if ($m->type === 'system') {
            throw ValidationException::withMessages(['message' => 'Activity lines cannot be pinned.']);
        }
        $m->update([
            'pinned_at' => now(),
            'pin_expires_at' => now()->addHours(self::PIN_DURATIONS[$data['duration'] ?? '7d']),
            'pinned_by' => $request->user()->id,
        ]);
        $this->emitUpdate($m);

        return ApiResponse::success($this->formatter->formatOne($m), 'Message pinned');
    }

    public function unpin(string $a, ?string $b = null): JsonResponse
    {
        $m = $this->message($a, $b);
        $m->update(['pinned_at' => null, 'pin_expires_at' => null, 'pinned_by' => null]);
        $this->emitUpdate($m);

        return ApiResponse::success($this->formatter->formatOne($m), 'Message unpinned');
    }

    /** Streams a message's media; inbound WhatsApp media is fetched from Meta once and kept on the public disk. */
    public function media(string $a, ?string $b = null): Response
    {
        $m = $this->message($a, $b);
        $upload = $m->media;
        if (! $upload) {
            return ApiResponse::error('This message has no media.', 404);
        }
        if ($upload->disk === 'meta') {
            $business = Business::findOrFail($m->business_id);
            $file = app(WhatsAppCloudService::class)->downloadMedia($business, (string) $upload->meta_media_id);
            $ext = self::extension($file['mime_type'], $upload->original_name);
            $path = 'media/'.$m->business_id.'/'.now()->format('Y/m').'/'.Str::uuid().($ext ? '.'.$ext : '');
            Storage::disk('public')->put($path, $file['contents']);
            $upload->update(['disk' => 'public', 'path' => $path, 'mime_type' => $file['mime_type'], 'size' => $file['size']]);
        }
        if (! Storage::disk($upload->disk)->exists($upload->path)) {
            return ApiResponse::error('The media file is no longer available.', 404);
        }

        return response(Storage::disk($upload->disk)->get($upload->path), 200, [
            'Content-Type' => $upload->mime_type ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="'.addcslashes($upload->original_name ?: basename($upload->path), '"\\').'"',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function sendRules(bool $needsConversation): array
    {
        return [
            'conversation_id' => [$needsConversation ? 'required' : 'nullable', 'uuid'],
            'type' => ['required', Rule::in(['text', 'template', 'image', 'video', 'audio', 'document', 'sticker', 'interactive', 'location'])],
            'text' => ['required_if:type,text', 'nullable', 'string', 'max:4096'],
            'reply_to_id' => ['nullable', 'uuid'],
            'client_message_id' => ['nullable', 'string', 'max:64'],
            'subject' => ['nullable', 'string', 'max:255'], // email chats: starts a new thread with this subject
            'template' => ['required_if:type,template', 'nullable', 'array'],
            'template.id' => ['nullable', 'uuid'],
            'template.name' => ['nullable', 'string', 'max:512'],
            'template.language' => ['nullable', 'string', 'max:10'],
            'template.variables' => ['nullable', 'array'],
            'template.components' => ['nullable', 'array'],
            'media' => ['required_if:type,image,video,audio,document,sticker', 'nullable', 'array'],
            'media.id' => ['nullable', 'uuid'],
            'media.url' => ['nullable', 'string', 'max:2048'],
            'media.mime_type' => ['nullable', 'string', 'max:128'],
            'media.file_name' => ['nullable', 'string', 'max:255'],
            'media.caption' => ['nullable', 'string', 'max:1024'],
            'interactive' => ['required_if:type,interactive', 'nullable', 'array'],
            'location' => ['required_if:type,location', 'nullable', 'array'],
            'location.latitude' => ['required_with:location', 'numeric', 'between:-90,90'],
            'location.longitude' => ['required_with:location', 'numeric', 'between:-180,180'],
            'location.name' => ['nullable', 'string', 'max:255'],
            'location.address' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** Validates the business rules up front (clear 4xx), then sends through the shared outbound service. */
    private function send(Conversation $c, array $data, Request $request, bool $precheck = true): Message
    {
        $user = $request->user();
        $business = Business::findOrFail($c->business_id);
        if ($precheck) {
            if ($c->isWhatsapp() && (! $business->phone_number_id || ! $business->access_token)) {
                throw WhatsAppException::notConnected();
            }
            if (! $c->isWhatsapp() && $data['type'] === 'template') {
                throw ValidationException::withMessages(['type' => 'WhatsApp templates can only be sent in a WhatsApp chat.']);
            }
            if ($c->contact?->is_blocked) {
                throw new WhatsAppException('This contact is blocked. Unblock them to send messages.', null, 400);
            }
            if ($data['type'] !== 'template' && ! $c->isWindowOpen()) {
                throw new WhatsAppException($c->isWhatsapp() ? 'The 24-hour customer service window is closed. Send an approved template message to re-open the conversation.'
                    : 'This channel only allows answers for 24 hours after the customer\'s last message. Wait until they write again.', 131047, 400);
            }
        }
        $extra = array_filter([
            'reply_to_id' => $data['reply_to_id'] ?? null,
            'client_message_id' => $data['client_message_id'] ?? null,
        ]);
        if ($c->channel === Conversation::EMAIL && trim((string) ($data['subject'] ?? '')) !== '') {
            $extra['payload'] = ['email' => ['subject' => trim($data['subject'])]];
        }

        $message = match ($data['type']) {
            'text' => $this->outbound->sendText($c, $data['text'], $user, 'user', $extra),
            'template' => $this->sendTemplate($c, $data['template'], $user),
            'interactive' => $this->outbound->sendInteractive($c, $data['interactive'], $user, 'user'),
            'location' => $this->outbound->sendLocation($c, $data['location'], $user, 'user', $extra),
            default => $this->outbound->sendMedia($c, $data['type'], $this->resolveMedia($data['media'], $data['type'], $user->id),
                $data['media']['caption'] ?? null, $user, 'user', $extra + array_filter(['filename' => $data['media']['file_name'] ?? null])),
        };
        if ($message->status !== 'failed') {
            $this->conversations->claimForSender($c->fresh(), $user);
        }

        return $message;
    }

    private function sendTemplate(Conversation $c, array $t, $user): Message
    {
        if (empty($t['id']) && empty($t['name'])) {
            throw ValidationException::withMessages(['template.name' => 'Provide template.id or template.name.']);
        }
        $template = ! empty($t['id']) ? MessageTemplate::findOrFail($t['id'])
            : MessageTemplate::where('name', $t['name'])->when(! empty($t['language']), fn ($q) => $q->where('language', $t['language']))
                ->orderByRaw("CASE WHEN status = 'APPROVED' THEN 0 ELSE 1 END")->first();
        if (! $template) {
            throw ValidationException::withMessages(['template.name' => 'Template not found. Sync templates from WhatsApp first.']);
        }
        if (! $template->isApproved()) {
            throw ValidationException::withMessages(['template.name' => 'Only approved templates can be sent (this one is '.$template->status.').']);
        }
        $components = $t['components'] ?? app(TemplateParams::class)->build($template, $t['variables'] ?? [], $c->contact);

        return $this->outbound->sendTemplate($c, $template, $components, $user);
    }

    /** media.id (upload id) | media.url pointing at one of our uploads | an external https URL. */
    private function resolveMedia(array $media, string $type, string $userId): MediaUpload|string
    {
        if (! empty($media['id'])) {
            return MediaUpload::findOrFail($media['id']);
        }
        $url = (string) ($media['url'] ?? '');
        $upload = MediaUpload::where('url', $url)->first();
        if (! $upload) {
            $prefix = rtrim(Storage::disk('public')->url(''), '/').'/';
            if (str_starts_with($url, $prefix)) {
                $upload = MediaUpload::where('disk', 'public')->where('path', substr($url, strlen($prefix)))->first();
            }
        }
        if ($upload) {
            return $upload;
        }
        if (! preg_match('#^https://#i', $url)) {
            throw ValidationException::withMessages(['media.url' => 'Upload the file first or provide a public https URL.']);
        }

        return $url;
    }

    private function sent(Message $m): JsonResponse
    {
        $payload = $this->formatter->formatOne($m);
        if ($m->status === 'failed') {
            return ApiResponse::success($payload, $m->error_message ?: 'WhatsApp rejected the message.', 201);
        }

        return ApiResponse::created($payload, 'Message sent');
    }

    /** Route shapes: /messages/{messageId}/x (a) and /conversations/{conversationId}/messages/{messageId}/x (a, b). */
    private function message(string $a, ?string $b): Message
    {
        $m = $b !== null ? Message::where('conversation_id', $a)->findOrFail($b) : Message::findOrFail($a);
        // Only messages of chats on the channels this member may work on.
        Conversation::withTrashed()->accessibleBy(request()->user())->findOrFail($m->conversation_id);

        return $m;
    }

    private function emitUpdate(Message $m): void
    {
        Realtime::emit(new MessageStatusChanged($m->business_id, [
            'conversation_id' => $m->conversation_id,
            'message_id' => $m->id,
            'message' => $this->formatter->formatOne($m),
        ]));
    }

    public static function extension(?string $mime, ?string $name): ?string
    {
        if ($name && ($ext = pathinfo($name, PATHINFO_EXTENSION))) {
            return strtolower(preg_replace('/[^a-z0-9]/i', '', $ext)) ?: null;
        }

        return match (strtok((string) $mime, ';')) {
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
            'video/mp4' => 'mp4', 'video/3gpp' => '3gp', 'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/aac' => 'aac',
            'audio/amr' => 'amr', 'audio/mp4' => 'm4a', 'application/pdf' => 'pdf', 'text/plain' => 'txt',
            default => null,
        };
    }
}
