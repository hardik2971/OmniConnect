<?php

namespace App\Services\Channels;

use App\Models\Conversation;

/** Finds the driver of a channel. */
final class Channels
{
    public const DRIVERS = [
        Conversation::TELEGRAM => TelegramDriver::class,
        Conversation::SMS => SmsDriver::class,
        Conversation::MESSENGER => MessengerDriver::class,
        Conversation::INSTAGRAM => InstagramDriver::class,
        Conversation::EMAIL => EmailDriver::class,
    ];

    public static function driver(string $type): ChannelDriver
    {
        return app(self::DRIVERS[$type]);
    }

    /** How an outside message id is kept in messages.wamid: ids of two channels, or two Telegram chats, can be equal. */
    public static function messageKey(string $connectionId, string $customer, string $id): string
    {
        $key = substr($connectionId, 0, 8).':'.$customer.':'.$id;

        return strlen($key) <= 190 ? $key : substr($connectionId, 0, 8).':'.hash('sha256', $key);
    }

    /** The choices of a saved interactive message. */
    public static function options(?array $payload): array
    {
        $action = $payload['interactive']['action'] ?? [];

        return collect($action['buttons'] ?? [])->map(fn ($b) => $b['reply'] ?? null)
            ->concat(collect($action['sections'] ?? [])->flatMap(fn ($s) => $s['rows'] ?? []))
            ->filter(fn ($o) => ! empty($o['id']) && ! empty($o['title']))
            ->map(fn ($o) => ['id' => (string) $o['id'], 'title' => (string) $o['title']])->values()->all();
    }
}
