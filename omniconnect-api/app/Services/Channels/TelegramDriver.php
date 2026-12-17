<?php

namespace App\Services\Channels;

use App\Exceptions\WhatsAppException;
use App\Models\ChannelConnection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** A Telegram bot. Customers start the chat; the bot token comes from @BotFather. */
class TelegramDriver extends ChannelDriver
{
    public const TEXT_LIMIT = 4096;

    /** Telegram lets a bot send about 30 messages a second. */
    public const CAMPAIGN_RATE = 25;

    private const CAPTION_LIMIT = 1024;

    private const MAX_DOWNLOAD = 20_000_000;

    public function check(array $input): array
    {
        $token = trim((string) ($input['bot_token'] ?? ''));
        $me = $this->call($token, 'getMe');

        return [
            'external_id' => (string) $me['id'], 'name' => (string) ($me['first_name'] ?? $me['username']),
            'credentials' => ['bot_token' => $token, 'secret' => Str::random(48)],
            'details' => ['username' => $me['username'] ?? null, 'link' => isset($me['username']) ? 'https://t.me/'.$me['username'] : null],
        ];
    }

    public function activate(ChannelConnection $c): void
    {
        $this->call($c->secret('bot_token'), 'setWebhook', [
            'url' => self::webhookUrl($c), 'secret_token' => $c->secret('secret'),
            'allowed_updates' => ['message', 'callback_query'],
        ]);
    }

    public function deactivate(ChannelConnection $c): void
    {
        $this->call($c->secret('bot_token'), 'deleteWebhook');
    }

    public function send(ChannelConnection $c, string $to, array $m): ?string
    {
        $token = $c->secret('bot_token');
        $id = null;
        $base = ['chat_id' => $to];
        if (! empty($m['reply_to'])) {
            $base['reply_parameters'] = ['message_id' => (int) $m['reply_to'], 'allow_sending_without_reply' => true];
        }
        $keyboard = empty($m['options']) ? [] : ['reply_markup' => ['inline_keyboard' => array_map(
            fn ($o) => [['text' => $o['title'], 'callback_data' => $o['id']]], $m['options'])]];
        $text = (string) ($m['text'] ?? '');

        if (! empty($m['location'])) {
            $sent = $this->call($token, 'sendLocation', $base + ['latitude' => $m['location']['latitude'], 'longitude' => $m['location']['longitude']]);
            $id = $sent['message_id'] ?? null;
            $text = implode("\n", array_filter([$m['location']['name'] ?? null, $m['location']['address'] ?? null]));
        }
        if (! empty($m['media'])) {
            [$method, $field] = match ($m['media']['type']) {
                'image' => ['sendPhoto', 'photo'],
                'video' => ['sendVideo', 'video'],
                'audio' => str_contains((string) $m['media']['mime'], 'ogg') ? ['sendVoice', 'voice'] : ['sendAudio', 'audio'],
                'sticker' => ['sendSticker', 'sticker'],
                default => ['sendDocument', 'document'],
            };
            $caption = $text !== '' && mb_strlen($text) <= self::CAPTION_LIMIT && $field !== 'sticker' ? ['caption' => $text] : [];
            $sent = $this->call($token, $method, $base + [$field => self::publicLink($m['media'])] + $caption);
            $id = $sent['message_id'] ?? null;
            $text = $caption ? '' : $text;
        }
        $parts = self::parts($text);
        foreach ($parts as $i => $part) {
            $sent = $this->call($token, 'sendMessage', $base + ['text' => $part] + ($i === count($parts) - 1 ? $keyboard : []));
            $id = $sent['message_id'] ?? $id;
        }

        return $id === null ? null : (string) $id;
    }

    public function events(ChannelConnection $c, array $payload): array
    {
        if ($tap = $payload['callback_query'] ?? null) {
            // Without this answer the button keeps spinning on the customer's phone.
            rescue(fn () => $this->call($c->secret('bot_token'), 'answerCallbackQuery', ['callback_query_id' => $tap['id']]), report: false);

            return [['kind' => 'message', 'id' => 'tap-'.$tap['id'], 'option' => (string) ($tap['data'] ?? '')] + $this->person($tap['from'] ?? [])];
        }
        $m = $payload['message'] ?? null;
        // A bot added to a group would otherwise turn every member into a contact.
        if (! $m || ($m['chat']['type'] ?? '') !== 'private') {
            return [];
        }
        $event = ['kind' => 'message', 'id' => (string) $m['message_id'], 'text' => $m['text'] ?? $m['caption'] ?? null, 'at' => $m['date'] ?? null] + $this->person($m['from'] ?? $m['chat']);
        if (isset($m['reply_to_message']['message_id'])) {
            $event['reply_to'] = (string) $m['reply_to_message']['message_id'];
        }
        if (isset($m['location'])) {
            $event['location'] = array_filter(['latitude' => $m['location']['latitude'], 'longitude' => $m['location']['longitude'],
                'name' => $m['venue']['title'] ?? null, 'address' => $m['venue']['address'] ?? null], fn ($v) => $v !== null);
        }
        foreach (['photo' => 'image', 'video' => 'video', 'video_note' => 'video', 'voice' => 'audio', 'audio' => 'audio', 'document' => 'document', 'sticker' => 'sticker'] as $key => $type) {
            if (! empty($m[$key])) {
                $file = $key === 'photo' ? end($m['photo']) : $m[$key];
                $event['media'] = ['type' => $type, 'file_id' => $file['file_id'], 'name' => $file['file_name'] ?? null, 'mime' => $file['mime_type'] ?? null];
                break;
            }
        }
        if (isset($m['contact'])) {
            $event['text'] = trim(($m['contact']['first_name'] ?? '').' '.($m['contact']['last_name'] ?? '')).': '.($m['contact']['phone_number'] ?? '');
        }

        return [$event];
    }

    public function download(ChannelConnection $c, array $media): ?array
    {
        $file = $this->call($c->secret('bot_token'), 'getFile', ['file_id' => $media['file_id']]);
        if (empty($file['file_path']) || ($file['file_size'] ?? 0) > self::MAX_DOWNLOAD) {
            return null;
        }
        $res = self::reach('Telegram', fn () => Http::timeout(40)->get('https://api.telegram.org/file/bot'.$c->secret('bot_token').'/'.$file['file_path']));

        return $res->successful() ? [$res->body(), $media['mime'] ?? null] : null;
    }

    private function person(array $p): array
    {
        return ['from' => (string) ($p['id'] ?? ''), 'name' => trim(($p['first_name'] ?? '').' '.($p['last_name'] ?? '')) ?: ($p['username'] ?? null), 'username' => $p['username'] ?? null];
    }

    private function call(string $token, string $method, array $body = []): array
    {
        if (! preg_match('/^\d+:[A-Za-z0-9_-]{20,}$/', $token)) {
            throw new WhatsAppException('This is not a Telegram bot token. It looks like 123456789:AAE… and comes from @BotFather.', null, 422);
        }
        $res = self::reach('Telegram', fn () => Http::timeout(20)->acceptJson()->post('https://api.telegram.org/bot'.$token.'/'.$method, $body));
        if (! $res->json('ok')) {
            throw new WhatsAppException(match ($res->status()) {
                401, 404 => 'Telegram doesn\'t accept this bot token. Copy it again from @BotFather.',
                403 => 'This person stopped the bot, so Telegram doesn\'t deliver messages to them.',
                default => 'Telegram: '.($res->json('description') ?: 'the request failed.'),
            }, null, 422);
        }
        $result = $res->json('result');

        return is_array($result) ? $result : [];
    }
}
