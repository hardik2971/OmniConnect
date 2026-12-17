<?php

namespace App\Services\Channels;

use App\Exceptions\WhatsAppException;
use App\Models\ChannelConnection;
use App\Models\ChannelIdentity;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\Inbox\OutboundMessageService;

/** Delivers a saved message on any channel except WhatsApp. A website visitor's browser collects it by itself. */
class ChannelSender
{
    /**
     * @return array{wamid?: ?string}
     *
     * @throws WhatsAppException
     */
    public function deliver(Conversation $c, Message $m, ?User $sender = null): array
    {
        if ($c->isWebchat()) {
            return [];
        }
        $identity = self::identity($c);
        $connection = $identity?->connection;
        if (! $connection || $connection->status !== ChannelConnection::CONNECTED) {
            throw new WhatsAppException((Conversation::CHANNELS[$c->channel] ?? 'This channel').' is not connected any more. Connect it again in Settings, Channels.', null, 409);
        }
        if (! $connection->isEnabled()) {
            throw new WhatsAppException((Conversation::CHANNELS[$c->channel] ?? 'This channel').' is switched off. Turn it on in Settings, Channels to send.', null, 409);
        }
        try {
            $id = Channels::driver($connection->type)->send($connection, $identity->external_id, $this->message($connection, $identity, $m, $sender));
        } catch (WhatsAppException $e) {
            $connection->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 1000)])->save();
            throw $e;
        }
        if ($connection->last_error) {
            $connection->forceFill(['last_error' => null])->save();
        }

        return ['wamid' => $id ? Channels::messageKey($connection->id, $identity->external_id, $id) : null];
    }

    public static function identity(Conversation $c): ?ChannelIdentity
    {
        return ChannelIdentity::query()->with('connection')->where('contact_id', $c->contact_id)
            ->whereHas('connection', fn ($q) => $q->where('type', $c->channel))->latest('last_seen_at')->first();
    }

    private function message(ChannelConnection $connection, ChannelIdentity $identity, Message $m, ?User $sender): array
    {
        $p = $m->payload ?? [];
        $text = (string) $m->text;
        if ($i = $p['interactive'] ?? null) {
            $text = implode("\n\n", array_filter([
                $i['header']['text'] ?? null, $i['body']['text'] ?? null, $i['footer']['text'] ?? null, $i['action']['parameters']['url'] ?? null,
            ]));
        } elseif ($m->type === 'text' && OutboundMessageService::signedBody($text, $sender, (string) $m->sender_type, $m->business_id) !== $text) {
            // WhatsApp shows *stars* as bold; the other channels would show the stars.
            $text = trim($sender->name).":\n".$text;
        }
        $options = [];
        foreach (Channels::options($p) as $n => $option) {
            // "message id:number" instead of the choice's own id, which can be longer than a channel allows.
            $options[] = ['id' => $m->id.':'.$n, 'title' => $option['title']];
        }
        $link = $m->media?->publicUrl() ?? $p['media']['link'] ?? $p['link'] ?? $p['image']['link'] ?? null;
        $prefix = Channels::messageKey($connection->id, $identity->external_id, '');

        return [
            'text' => $m->type === 'location' ? null : $text,
            'options' => $options,
            'media' => $link && in_array($m->type, OutboundMessageService::MEDIA_TYPES, true) ? [
                'type' => $m->type, 'url' => $link, 'mime' => $m->media?->mime_type,
                'name' => $m->media?->original_name ?? $p['media']['file_name'] ?? $p['filename'] ?? null,
            ] : null,
            'location' => $p['location'] ?? null,
            'reply_to' => $m->reply_to_wamid && str_starts_with($m->reply_to_wamid, $prefix) ? substr($m->reply_to_wamid, strlen($prefix)) : null,
            // Email: subject / html chosen by the sender, and the saved message itself (the driver stores the mail headers on it).
            'email' => $p['email'] ?? null,
            'record' => $m,
        ];
    }
}
