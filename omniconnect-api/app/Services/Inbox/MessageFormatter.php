<?php

namespace App\Services\Inbox;

use App\Models\Contact;
use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Turns Message rows into the inbox wire format:
 * { id, conversation_id, direction: in|out, type, text, media, template, interactive, location, contacts,
 *   reactions, reply_to_id, reply_to, sender{id,name,type}, status, error, pin, created_at, … }.
 */
class MessageFormatter
{
    private const STATUS_OUT = ['pending' => 'queued', 'sent' => 'sent', 'delivered' => 'delivered', 'read' => 'read', 'failed' => 'failed'];

    /** @param  iterable<Message>  $messages */
    public function formatMany(iterable $messages): array
    {
        $messages = new \Illuminate\Database\Eloquent\Collection(collect($messages)->all());
        if ($messages->isEmpty()) {
            return [];
        }
        $messages->loadMissing(['media', 'template:id,name,language,components', 'conversation:id,contact_id']);

        $userIds = $messages->whereIn('sender_type', ['user'])->pluck('sender_id')->filter()->unique();
        $users = $userIds->isEmpty() ? collect() : User::whereIn('id', $userIds)->get(['id', 'name', 'email'])->keyBy('id');
        $contactNames = Contact::whereIn('id', $messages->pluck('conversation.contact_id')->filter()->unique())->pluck('name', 'id');

        $replyIds = $messages->map(fn (Message $m) => $m->payload['reply_to_id'] ?? null)->filter()->unique();
        $replies = $replyIds->isEmpty() ? collect() : Message::whereIn('id', $replyIds)->get(['id', 'type', 'text', 'direction'])->keyBy('id');

        return $messages->map(fn (Message $m) => $this->format($m, $users, $replies, $contactNames))->values()->all();
    }

    public function formatOne(Message $message): array
    {
        return $this->formatMany([$message])[0];
    }

    public function format(Message $m, ?Collection $users = null, ?Collection $replies = null, ?Collection $contactNames = null): array
    {
        $payload = $m->payload ?? [];
        $replyToId = $payload['reply_to_id'] ?? null;
        $reply = $replyToId ? ($replies?->get($replyToId) ?? Message::find($replyToId, ['id', 'type', 'text', 'direction'])) : null;

        return [
            'id' => $m->id,
            'conversation_id' => $m->conversation_id,
            'wamid' => $m->wamid,
            'direction' => $m->direction === 'inbound' ? 'in' : 'out',
            'type' => $m->type,
            'text' => $m->text,
            'media' => $this->media($m),
            'template' => $m->type === 'template' ? [
                'id' => $m->template_id,
                'name' => $m->template?->name ?? ($payload['template']['name'] ?? null),
                'language' => $m->template?->language ?? ($payload['template']['language'] ?? null),
                'body' => $payload['template']['body'] ?? null,
                'variables' => $payload['template']['variables'] ?? (object) [],
            ] : null,
            'interactive' => $this->interactive($payload),
            'referral' => is_array($payload['referral'] ?? null) ? array_intersect_key($payload['referral'], array_flip(['source_type', 'source_id', 'headline', 'body'])) : null,
            'location' => $payload['location'] ?? null,
            'contacts' => $payload['contacts'] ?? null,
            // Email chats: the headers; the HTML itself is fetched with GET /email/messages/{id}/html.
            'email' => is_array($payload['email'] ?? null) ? array_intersect_key($payload['email'], array_flip(['subject', 'from', 'from_name', 'to', 'cc', 'automated', 'attachment']))
                + ['has_html' => ! empty($payload['email']['html'])] : null,
            'reactions' => $m->reactions ?: null,
            'reply_to_id' => $replyToId,
            'reply_to' => $reply ? ['id' => $reply->id, 'text' => $reply->text, 'type' => $reply->type, 'direction' => $reply->direction === 'inbound' ? 'in' : 'out'] : null,
            'sender' => $this->sender($m, $users, $contactNames),
            'status' => $m->type === 'system' || $m->direction === 'inbound' ? ($m->direction === 'inbound' && $m->status === 'read' ? 'read' : null) : (self::STATUS_OUT[$m->status] ?? null),
            'error' => $m->error_code ? ['code' => $m->error_code, 'message' => (string) $m->error_message] : null,
            'pin' => $m->pinned_at && $m->pin_expires_at && $m->pin_expires_at->isFuture()
                ? ['pinned_at' => $m->pinned_at->toIso8601String(), 'expires_at' => $m->pin_expires_at->toIso8601String(), 'pinned_by' => $m->pinned_by]
                : null,
            'client_message_id' => $m->client_message_id,
            'created_at' => $m->created_at?->toIso8601String(),
            'sent_at' => $m->sent_at?->toIso8601String(),
            'delivered_at' => $m->delivered_at?->toIso8601String(),
            'read_at' => $m->read_at?->toIso8601String(),
        ];
    }

    private function media(Message $m): ?array
    {
        $media = $m->media;
        if (! $media) {
            return null;
        }
        $url = $media->publicUrl();

        return [
            'id' => $media->id,
            'url' => $url ?? url('/api/v1/conversations/'.$m->conversation_id.'/messages/'.$m->id.'/media'),
            'download_path' => '/conversations/'.$m->conversation_id.'/messages/'.$m->id.'/media',
            'mime_type' => $media->mime_type,
            'file_name' => $media->original_name,
            'size_bytes' => $media->size ?: null,
            'caption' => in_array($m->type, ['image', 'video', 'document'], true) ? $m->text : null,
        ];
    }

    private function interactive(array $payload): ?array
    {
        $i = $payload['interactive'] ?? null;
        if (! is_array($i)) {
            return null;
        }
        if (isset($i['flow_response'])) {
            $answers = is_array($i['flow_response']) ? $i['flow_response'] : [];
            unset($answers['flow_token']);

            return ['variant' => 'flow', 'flow_response' => (object) $answers];
        }
        if (($i['type'] ?? '') === 'product_list') {
            return ['variant' => 'product_list', 'buttons' => []];
        }
        $buttons = collect($i['action']['buttons'] ?? [])->map(fn ($b) => $b['reply']['title'] ?? $b['title'] ?? null)->filter()->values()->all();
        if (! $buttons && isset($i['action']['sections'])) {
            $buttons = collect($i['action']['sections'])->flatMap(fn ($s) => collect($s['rows'] ?? [])->pluck('title'))->filter()->values()->all();

            return ['variant' => 'list', 'buttons' => $buttons, 'list_button' => $i['action']['button'] ?? null];
        }
        if (! $buttons && isset($i['reply'])) {
            return ['variant' => 'reply', 'reply' => $i['reply']];
        }

        return ['variant' => $i['type'] ?? 'button', 'buttons' => $buttons];
    }

    private function sender(Message $m, ?Collection $users, ?Collection $contactNames): array
    {
        return match ($m->sender_type) {
            'contact' => ['id' => $m->sender_id, 'name' => $contactNames?->get($m->conversation?->contact_id) ?? $m->conversation?->contact?->name ?? 'Customer', 'type' => 'customer'],
            'user' => ['id' => $m->sender_id, 'name' => $users?->get($m->sender_id)?->name ?? User::find($m->sender_id)?->name ?? 'Agent', 'type' => 'agent'],
            'bot', 'ai' => ['id' => $m->sender_id, 'name' => $m->sender_type === 'ai' ? 'AI Agent' : 'Bot', 'type' => 'bot'],
            'campaign' => ['id' => $m->sender_id, 'name' => 'Campaign', 'type' => 'bot'],
            default => ['id' => $m->sender_id, 'name' => $m->payload['by'] ?? 'System', 'type' => $m->sender_type],
        };
    }

    /** One-line preview used for the conversation list / notifications. */
    public static function preview(string $type, ?string $text): string
    {
        $labels = ['image' => '📷 Photo', 'video' => '🎥 Video', 'audio' => '🎵 Audio', 'document' => '📄 Document',
            'sticker' => 'Sticker', 'location' => '📍 Location', 'contacts' => '👤 Contact', 'template' => '📝 Template',
            'interactive' => 'Interactive message', 'order' => '🛒 Order'];
        $text = trim((string) $text);
        if ($text !== '') {
            return mb_substr(($type !== 'text' && isset($labels[$type]) && $type !== 'template' && $type !== 'interactive' ? $labels[$type].': ' : '').$text, 0, 250);
        }

        return $labels[$type] ?? ucfirst($type);
    }
}
