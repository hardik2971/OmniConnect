<?php

namespace App\Services\Email;

use App\Models\Message;
use App\Services\Channels\Channels;

/**
 * Keeps email replies in the customer's thread. Every email message stores its headers in payload.email
 * (subject, message_id, in_reply_to, references). messages.wamid holds Channels::messageKey(connection, customer address,
 * sha1(Message-ID)), so an incoming In-Reply-To or References finds the message it answers with one indexed lookup.
 */
class EmailThreading
{
    /** How many earlier ids a References header carries at most. */
    private const MAX_REFERENCES = 20;

    public static function hash(string $messageId): string
    {
        return sha1(mb_strtolower(trim($messageId, "<> \t")));
    }

    public static function key(string $connectionId, string $customer, string $messageId): string
    {
        return Channels::messageKey($connectionId, mb_strtolower($customer), self::hash($messageId));
    }

    /**
     * Subject and threading headers for a message about to be sent. A subject typed by the agent starts a new thread;
     * otherwise the mail answers the message it quotes, or the latest email of the chat.
     *
     * @return array{subject: string, in_reply_to: ?string, references: string[]}
     */
    public function forReply(?Message $record, string $subject, string $sender): array
    {
        if ($subject !== '') {
            return ['subject' => mb_substr($subject, 0, 255), 'in_reply_to' => null, 'references' => []];
        }
        $parent = $record ? $this->parent($record) : null;
        if (! $parent) {
            return ['subject' => 'Message from '.($sender !== '' ? $sender : 'us'), 'in_reply_to' => null, 'references' => []];
        }
        $e = $parent->payload['email'];
        $previous = trim((string) ($e['subject'] ?? ''));
        $references = array_values(array_unique(array_merge((array) ($e['references'] ?? []), [$e['message_id']])));

        return [
            'subject' => self::reply($previous),
            'in_reply_to' => $e['message_id'],
            'references' => array_slice($references, -self::MAX_REFERENCES),
        ];
    }

    /** "Re: " in front, once. */
    public static function reply(string $subject): string
    {
        if ($subject === '') {
            return 'Re: your message';
        }

        return preg_match('/^\s*(re|aw|sv|antw|r)\s*:/i', $subject) ? $subject : mb_substr('Re: '.$subject, 0, 255);
    }

    private function parent(Message $record): ?Message
    {
        $has = fn (?Message $m) => $m && ! empty($m->payload['email']['message_id']);
        if ($record->reply_to_wamid) {
            $quoted = Message::where('conversation_id', $record->conversation_id)->where('wamid', $record->reply_to_wamid)->first();
            if ($has($quoted)) {
                return $quoted;
            }
        }

        return Message::where('conversation_id', $record->conversation_id)->whereKeyNot($record->id)
            ->whereIn('type', ['text', 'image', 'video', 'audio', 'document'])
            ->latest('created_at')->limit(50)->get()->first($has);
    }
}
