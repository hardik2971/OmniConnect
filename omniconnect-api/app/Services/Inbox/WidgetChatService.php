<?php

namespace App\Services\Inbox;

use App\Events\Domain\ContactCreated;
use App\Events\Realtime\MessageStatusChanged;
use App\Models\Business;
use App\Models\BusinessHours;
use App\Models\ChatWidget;
use App\Models\ChatWidgetVisitor;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\TeamInboxSetting;
use App\Models\User;
use App\Services\Contacts\ContactService;
use App\Support\Realtime;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Chats that start on a business's website. A visitor becomes a contact with their first message. */
class WidgetChatService
{
    private const PER_PAGE = 50;

    private const PER_MINUTE = 20;

    public function __construct(
        private ConversationService $conversations,
        private InboundMessageService $inbound,
        private ContactService $contacts,
        private UploadService $uploads,
    ) {}

    public function publicConfig(ChatWidget $w): array
    {
        $business = Business::find($w->business_id);
        $hours = BusinessHours::where('business_id', $w->business_id)->first();
        $service = app(BusinessHoursService::class);

        return $w->options() + [
            'business_name' => (string) $business?->name,
            'is_open' => $service->isWithinWorkingHours($service->normalise($hours?->working_hours_config ?? [], $business?->timezone ?: config('app.timezone'))),
        ];
    }

    public function profile(ChatWidgetVisitor $v): array
    {
        return array_merge(['name' => null, 'email' => null, 'phone' => null], $v->profile ?? []);
    }

    /**
     * What the visitor says about themselves. It isn't checked, so it never links them to an existing contact and the
     * number isn't saved as their WhatsApp number: it is kept as a detail for the team to look at.
     */
    public function saveProfile(ChatWidgetVisitor $v, array $data): void
    {
        $clean = array_filter(array_map(fn ($x) => trim((string) $x), array_intersect_key($data, array_flip(['name', 'email', 'phone']))), fn ($x) => $x !== '');
        $v->update(['profile' => array_merge($v->profile ?? [], $clean) ?: null]);
        if ($v->contact) {
            $v->contact->update($this->contactFields($clean, $v->contact));
            if ($c = $this->conversation($v)) {
                $this->conversations->broadcast($c);
            }
        }
    }

    /** @return array{messages: array, profile: array, blocked: bool} */
    public function thread(ChatWidgetVisitor $v, ?string $after, bool $seen): array
    {
        if (! $v->last_seen_at || $v->last_seen_at->lt(now()->subMinute())) {
            $v->forceFill(['last_seen_at' => now()])->save();
        }
        $empty = ['messages' => [], 'profile' => $this->profile($v), 'blocked' => (bool) $v->contact?->is_blocked];
        if (! $c = $this->conversation($v)) {
            return $empty;
        }
        $q = Message::visibleIn($c)->with('media')->where('type', '!=', 'system')->where('status', '!=', 'failed');
        if ($after && $ref = Message::visibleIn($c)->find($after)) {
            $q->where('created_at', '>=', $ref->createdAtExact())->whereKeyNot($ref->id);
        }
        $rows = $q->orderByDesc('created_at')->limit(self::PER_PAGE)->get()->reverse()->values();
        $this->markDelivered($c, $seen);

        return ['messages' => $this->format($rows)] + $empty;
    }

    /** @param  array  $data  text | option{id,title}, client_message_id */
    public function receive(ChatWidget $w, ChatWidgetVisitor $v, array $data): array
    {
        if (! empty($data['option'])) {
            $reply = ['id' => $data['option']['id'], 'title' => $data['option']['title']];

            return $this->store($w, $v, ['type' => 'interactive', 'text' => $reply['title'], 'payload' => [
                'interactive' => ['type' => 'button_reply', 'reply' => $reply, 'button_reply' => $reply], 'button_reply' => $reply,
            ]], $data['client_message_id'] ?? null);
        }
        $text = trim((string) $data['text']);
        if ($text === '') {
            throw ValidationException::withMessages(['text' => 'Write a message first.']);
        }

        return $this->store($w, $v, ['type' => 'text', 'text' => $text], $data['client_message_id'] ?? null);
    }

    public function receiveFile(ChatWidget $w, ChatWidgetVisitor $v, UploadedFile $file, ?string $clientId): array
    {
        $this->guard($v);
        // A WebP picture would be filed as a sticker; send it as a document instead.
        $upload = $this->uploads->store($file, $file->getMimeType() === 'image/webp' ? 'document' : null, null, 'webchat');

        return $this->store($w, $v, ['type' => $upload->media_type, 'media_id' => $upload->id], $clientId);
    }

    // ── internals ────────────────────────────────────────────────────────────

    private function guard(ChatWidgetVisitor $v): void
    {
        if ($v->contact?->is_blocked) {
            throw new HttpException(403, 'You can\'t send messages in this chat.');
        }
        if (! RateLimiter::attempt('widget-visitor:'.$v->id, self::PER_MINUTE, fn () => true)) {
            throw new HttpException(429, 'You are sending messages too quickly. Wait a minute and try again.');
        }
    }

    private function store(ChatWidget $w, ChatWidgetVisitor $v, array $attrs, ?string $clientId): array
    {
        $clientId = $clientId ? 'web-'.substr(hash('sha256', $v->id.'|'.$clientId), 0, 60) : null;
        if ($clientId && $existing = Message::where('client_message_id', $clientId)->first()) {
            return $this->format(collect([$existing]))[0];
        }
        if (! isset($attrs['media_id'])) {
            $this->guard($v);
        }
        $contact = $v->contact ?? $this->createContact($w, $v);
        [$conversation, $isNew] = $this->conversations->openForInbound($contact, Conversation::WEBCHAT);
        $payload = ($attrs['payload'] ?? []) + ['webchat' => array_filter(['widget' => $w->name, 'page_url' => $v->page_url])];
        $message = $this->inbound->store(Business::findOrFail($w->business_id), $contact, $conversation, $isNew,
            ['payload' => $payload, 'client_message_id' => $clientId] + $attrs, now());
        $v->forceFill(['last_seen_at' => now()])->save();

        return $this->format(collect([$message]))[0];
    }

    private function createContact(ChatWidget $w, ChatWidgetVisitor $v): Contact
    {
        $profile = $v->profile ?? [];
        $contact = Contact::create(array_merge([
            'name' => 'Website visitor '.strtoupper(substr($v->id, 0, 4)),
            'source' => $this->contacts->ensureSource('Website chat'),
            'allow_campaign' => false,
        ], $this->contactFields($profile, null)));
        $v->update(['contact_id' => $contact->id]);
        $v->setRelation('contact', $contact);
        ContactCreated::dispatch($contact);

        return $contact;
    }

    private function contactFields(array $profile, ?Contact $contact): array
    {
        $fields = array_intersect_key($profile, array_flip(['name', 'email']));
        if (! empty($profile['phone'])) {
            $fields['attributes'] = array_merge($contact?->getAttribute('attributes') ?? [], ['website_phone' => $profile['phone']]);
        }

        return $fields;
    }

    private function conversation(ChatWidgetVisitor $v): ?Conversation
    {
        return $v->contact_id ? Conversation::where('contact_id', $v->contact_id)->where('channel', Conversation::WEBCHAT)->first() : null;
    }

    /** The visitor's browser has the messages (and, with the window open, they were seen): show it to the team. */
    private function markDelivered(Conversation $c, bool $seen): void
    {
        $rows = Message::visibleIn($c)->where('direction', 'outbound')->where('type', '!=', 'system')->whereIn('status', $seen ? ['sent', 'delivered'] : ['sent'])->get();
        foreach ($rows as $m) {
            $m->update(['status' => $seen ? 'read' : 'delivered', 'delivered_at' => $m->delivered_at ?? now()] + ($seen ? ['read_at' => now()] : []));
            Realtime::emit(new MessageStatusChanged($m->business_id, ['conversation_id' => $c->id, 'message_id' => $m->id, 'status' => $m->status]));
        }
    }

    /** @param  Collection<int, Message>  $rows */
    private function format(Collection $rows): array
    {
        // Names of team members are shown only when they chose to sign their replies.
        $senders = $rows->where('sender_type', 'user')->pluck('sender_id')->filter()->unique();
        $signed = $senders->isEmpty() ? collect() : TeamInboxSetting::whereIn('user_id', $senders)->where('show_agent_name', true)->pluck('user_id');
        $names = $signed->isEmpty() ? collect() : User::whereIn('id', $signed)->pluck('name', 'id');

        return $rows->map(function (Message $m) use ($names) {
            $p = $m->payload ?? [];
            $link = $m->media?->publicUrl() ?? $p['media']['link'] ?? $p['link'] ?? $p['image']['link'] ?? null;
            $action = $p['interactive']['action'] ?? [];
            $options = collect($action['buttons'] ?? [])->map(fn ($b) => $b['reply'] ?? null)
                ->concat(collect($action['sections'] ?? [])->flatMap(fn ($s) => $s['rows'] ?? []))
                ->filter(fn ($o) => ! empty($o['id']) && ! empty($o['title']))
                ->map(fn ($o) => ['id' => (string) $o['id'], 'title' => (string) $o['title']])->values()->all();

            return [
                'id' => $m->id,
                'from' => $m->direction === 'inbound' ? 'visitor' : 'team',
                'type' => $m->type,
                'text' => $m->text,
                'name' => $m->sender_type === 'user' ? $names->get($m->sender_id) : null,
                'media' => $link ? ['url' => $link, 'mime_type' => $m->media?->mime_type, 'file_name' => $m->media?->original_name ?? $p['media']['file_name'] ?? $p['filename'] ?? null] : null,
                'options' => $m->direction === 'outbound' ? $options : [],
                'created_at' => $m->created_at?->toIso8601String(),
            ];
        })->values()->all();
    }
}
