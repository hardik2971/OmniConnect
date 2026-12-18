<?php

namespace App\Services\Email;

use App\Events\Domain\ContactCreated;
use App\Events\Realtime\MessageCreated;
use App\Events\Realtime\MessageStatusChanged;
use App\Exceptions\WhatsAppException;
use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\ChannelIdentity;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\MediaUpload;
use App\Models\Message;
use App\Services\Contacts\ContactService;
use App\Services\Inbox\ConversationService;
use App\Services\Inbox\InboundMessageService;
use App\Services\Inbox\MessageFormatter;
use App\Services\Inbox\UploadService;
use App\Support\Realtime;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Reads new mail from a connected mailbox into the inbox.
 *
 * - Incremental by IMAP UID (sync_state.last_uid); the first read takes only the last FIRST_SYNC_DAYS days. A mail that
 *   fails stops the read there and is tried again next time (sync_state.failed_uid / failed_tries); after MAX_TRIES reads
 *   it is passed over. Reading a mail again never stores it twice (its Message-ID is the message key).
 * - One chat per customer address, like every channel. Headers are kept on each message (payload.email), so answers go
 *   out in the customer's thread, and a reply that quotes an older message points at it (reply_to_wamid).
 * - Loops: our own mail and bounces never become chats (a bounce marks the sent message as failed). Mail sent by a
 *   machine (out-of-office, newsletters, no-reply senders) never creates a contact, and never starts an automation.
 * - A switched-off mailbox is not read; the mail waits on the server and comes in when it is switched on again.
 */
class EmailInboxService
{
    public const FIRST_SYNC_DAYS = 3;

    public const BATCH = 50;

    /** Reads a failing mail gets before it is passed over (a broken mail must not hold up the mailbox for good). */
    public const MAX_TRIES = 5;

    public function __construct(
        private MailboxClient $mailbox,
        private EmailParser $parser,
        private ConversationService $conversations,
        private InboundMessageService $inbound,
        private ContactService $contacts,
        private UploadService $uploads,
        private MessageFormatter $formatter,
    ) {}

    /** @return int messages put in the inbox. Call inside Tenant::run() for the connection's business. */
    public function poll(ChannelConnection $c): int
    {
        if ($c->type !== Conversation::EMAIL || $c->status !== ChannelConnection::CONNECTED || ! $c->isEnabled()) {
            return 0;
        }
        $state = (array) ($c->sync_state ?? []);
        $after = isset($state['last_uid']) ? (int) $state['last_uid'] : null;
        try {
            $account = EmailAccount::fromArray($c->credentials ?? []);
            $box = $this->mailbox->fetch($account, $after, now()->subDays(self::FIRST_SYNC_DAYS), self::BATCH);
            if ($after !== null && isset($state['uidvalidity']) && (int) $box['uidvalidity'] !== (int) $state['uidvalidity']) {
                // The server numbered the inbox again: read by date; mail already here is recognised by its Message-ID.
                $after = null;
                $since = Carbon::parse($state['last_polled_at'] ?? now())->subDay();
                $box = $this->mailbox->fetch($account, null, $since, self::BATCH);
            }
        } catch (WhatsAppException $e) {
            $c->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 1000), 'sync_state' => ['last_polled_at' => now()->toIso8601String()] + $state])->save();

            return 0;
        }

        $stored = 0;
        $last = $after ?? 0;
        // A mail that failed on an earlier read: its UID and how many reads it has failed (same numbering only).
        $sameBox = ! isset($state['uidvalidity']) || (int) $box['uidvalidity'] === (int) $state['uidvalidity'];
        $failed = $sameBox && isset($state['failed_uid']) ? ['uid' => (int) $state['failed_uid'], 'tries' => (int) ($state['failed_tries'] ?? 0)] : null;
        $messages = $box['messages'];
        usort($messages, fn ($a, $b) => (int) $a['uid'] <=> (int) $b['uid']);
        foreach ($messages as $item) {
            $uid = (int) $item['uid'];
            try {
                if ($item['raw'] !== null && $this->receive($c, $account, $item['raw'])) {
                    $stored++;
                }
                if ($failed && $failed['uid'] === $uid) {
                    $failed = null;
                }
            } catch (\Throwable $e) {
                // The last-read UID stays before this mail, so the next read tries it again (a lock wait or a database
                // hiccup passes). A mail that keeps failing (it can't be read) is passed over after MAX_TRIES reads.
                $tries = ($failed && $failed['uid'] === $uid ? $failed['tries'] : 0) + 1;
                if ($tries < self::MAX_TRIES) {
                    $failed = ['uid' => $uid, 'tries' => $tries];
                    Log::warning('An email could not be put in the inbox; it is read again next time', ['connection_id' => $c->id, 'uid' => $uid, 'try' => $tries, 'error' => $e->getMessage()]);
                    break;
                }
                $failed = null;
                Log::error('An email was passed over after failing '.$tries.' times', ['connection_id' => $c->id, 'uid' => $uid, 'error' => $e->getMessage()]);
            }
            $last = max($last, $uid);
        }
        $c->forceFill([
            'sync_state' => array_filter([
                'uidvalidity' => (int) $box['uidvalidity'], 'last_uid' => $last ?: null, 'last_polled_at' => now()->toIso8601String(),
                'failed_uid' => $failed['uid'] ?? null, 'failed_tries' => $failed['tries'] ?? null,
            ], fn ($v) => $v !== null) + ['last_uid' => null],
            'last_error' => null,
        ])->save();

        return $stored;
    }

    /** @return bool true when the mail was put in the inbox */
    public function receive(ChannelConnection $c, EmailAccount $account, string $raw): bool
    {
        $p = $this->parser->parse($raw);
        $from = $p['from']['email'];
        if ($from === '' || $from === $account->email) {
            return false; // our own mail (a copy, or sent from the mail program)
        }
        if ($p['bounce']) {
            $this->bounced($c, $p['bounced_ids']);

            return false;
        }
        $hash = EmailThreading::hash($p['message_id']);
        if (Message::where('direction', 'outbound')->where('wamid', 'like', substr($c->id, 0, 8).':%:'.$hash)->exists()) {
            return false; // a message we sent, coming back
        }

        return (bool) Cache::lock('email-in:'.$c->id.':'.$from, 60)->block(20, function () use ($c, $p, $from) {
            $key = EmailThreading::key($c->id, $from, $p['message_id']);
            if (Message::where('wamid', $key)->exists()) {
                return false;
            }
            $identity = $this->identity($c, $p);
            if (! $identity) {
                return false; // a machine writing from an address we don't know
            }
            $contact = $identity->contact;
            [$conversation, $isNew] = $this->conversations->openForInbound($contact, Conversation::EMAIL);
            $text = EmailParser::withoutQuote($p['text']);
            $html = $p['html'] ? HtmlSanitizer::clean($p['html']) : '';
            $attrs = [
                'wamid' => $key,
                'type' => 'text',
                'text' => mb_substr($text !== '' ? $text : ($p['attachments'] ? '' : '(no text)'), 0, 60000) ?: null,
                'payload' => ['email' => array_filter([
                    'subject' => $p['subject'], 'message_id' => $p['message_id'], 'in_reply_to' => $p['in_reply_to'],
                    'references' => $p['references'] ?: null, 'from' => $from, 'from_name' => $p['from']['name'],
                    'to' => $p['to'] ?: null, 'cc' => $p['cc'] ?: null, 'html' => $html !== '' ? $html : null,
                    'automated' => $p['automated'],
                ], fn ($v) => $v !== null && $v !== '')],
            ];
            if ($parent = $this->parent($c, $conversation, $from, $p)) {
                $attrs['reply_to_wamid'] = $parent->wamid;
            }
            $at = $p['date'] ? $p['date']->copy()->min(now())->max(now()->subDays(30)) : now();
            $business = Business::findOrFail($c->business_id);
            $automate = $c->isEnabled() && $p['automated'] === null;
            $message = $this->inbound->store($business, $contact, $conversation, $isNew, $attrs, $at, $automate);
            $this->attachments($c, $conversation, $message, $p);

            // The chat list shows the subject first.
            if ($p['subject'] !== '') {
                $conversation->refresh()->forceFill(['last_message_preview' => mb_substr($p['subject'].' · '.MessageFormatter::preview('text', $text), 0, 250)])->save();
                $this->conversations->broadcast($conversation);
            }
            $identity->update(['last_seen_at' => now()]);
            $c->forceFill(['last_inbound_at' => now()])->save();

            return true;
        });
    }

    /** The customer's identity on this mailbox: known address, a contact with this email, or a new contact. */
    private function identity(ChannelConnection $c, array $p): ?ChannelIdentity
    {
        $from = $p['from']['email'];
        $identity = ChannelIdentity::with('contact')->where('channel_connection_id', $c->id)->where('external_id', $from)->first();
        if ($identity?->contact) {
            return $identity;
        }
        $contact = Contact::whereRaw('LOWER(email) = ?', [$from])->orderBy('created_at')->first();
        if (! $contact) {
            if ($p['automated'] !== null) {
                return null;
            }
            $name = $p['from']['name'] ?: ucfirst(strtok($from, '@'));
            $contact = Contact::create([
                'name' => mb_substr($name, 0, 255), 'email' => $from, 'source' => $this->contacts->ensureSource('Email'),
                'allow_campaign' => false, // writing to us is not a yes to marketing
            ]);
            ContactCreated::dispatch($contact);
        }
        $identity = $identity ?? ChannelIdentity::create(['channel_connection_id' => $c->id, 'external_id' => $from, 'contact_id' => $contact->id, 'last_seen_at' => now()]);
        if ($identity->contact_id !== $contact->id) {
            $identity->update(['contact_id' => $contact->id]); // its contact was deleted
        }

        return $identity->setRelation('contact', $contact);
    }

    /** The earlier message of this chat that the mail answers (In-Reply-To first, then References, newest first). */
    private function parent(ChannelConnection $c, Conversation $conversation, string $from, array $p): ?Message
    {
        $ids = array_values(array_unique(array_filter(array_merge([$p['in_reply_to']], array_reverse($p['references'])))));
        if (! $ids) {
            return null;
        }
        $keys = array_map(fn ($id) => EmailThreading::key($c->id, $from, $id), array_slice($ids, 0, 20));
        $found = Message::where('conversation_id', $conversation->id)->whereIn('wamid', $keys)->get()->keyBy('wamid');
        foreach ($keys as $k) {
            if ($found->has($k)) {
                return $found[$k];
            }
        }

        return null;
    }

    /** Each attachment becomes a file message right after the email, without notifying again. */
    private function attachments(ChannelConnection $c, Conversation $conversation, Message $email, array $p): void
    {
        foreach ($p['attachments'] as $n => $a) {
            $upload = $this->store($c, $a);
            $m = new Message([
                'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'contact', 'status' => 'received',
                'wamid' => $email->wamid.'#'.($n + 1),
                'type' => $upload?->media_type ?? 'text', 'media_id' => $upload?->id,
                'text' => $upload ? null : '[An attachment that could not be saved: '.$a['name'].']',
                'payload' => ['email' => ['message_id' => $p['message_id'], 'subject' => $p['subject'], 'attachment' => true]],
            ]);
            $m->business_id = $c->business_id;
            $m->created_at = $email->created_at->copy()->addMilliseconds($n + 1);
            $m->save();
            Realtime::emit(new MessageCreated($c->business_id, ['conversation_id' => $conversation->id, 'message' => $this->formatter->formatOne($m)]));
        }
    }

    private function store(ChannelConnection $c, array $a): ?MediaUpload
    {
        $tmp = tempnam(sys_get_temp_dir(), 'eml');
        try {
            file_put_contents($tmp, $a['content']);
            $file = new UploadedFile($tmp, $a['name'], $a['mime'], null, true);
            try {
                return $this->uploads->store($file, null, null, 'channels');
            } catch (ValidationException) {
                return $this->uploads->store($file, 'document', null, 'channels'); // e.g. a picture format WhatsApp doesn't take
            }
        } catch (\Throwable $e) {
            Log::info('An email attachment was not kept', ['connection_id' => $c->id, 'error' => $e->getMessage()]);

            return null;
        } finally {
            @unlink($tmp);
        }
    }

    /** A bounce: the email we sent did not arrive. */
    private function bounced(ChannelConnection $c, array $ids): void
    {
        foreach (array_slice($ids, 0, 5) as $id) {
            $m = Message::where('direction', 'outbound')->where('created_at', '>', now()->subDays(14))
                ->where('wamid', 'like', substr($c->id, 0, 8).':%:'.EmailThreading::hash($id))->first();
            if ($m && in_array($m->status, ['pending', 'sent', 'delivered'], true)) {
                $error = 'The email could not be delivered. Check the address.';
                $m->update(['status' => 'failed', 'error_code' => 'NOT_DELIVERED', 'error_message' => $error]);
                Realtime::emit(new MessageStatusChanged($m->business_id, ['conversation_id' => $m->conversation_id, 'message_id' => $m->id, 'status' => 'failed', 'error_message' => $error]));
            }
        }
    }
}
