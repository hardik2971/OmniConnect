<?php

namespace App\Services\Inbox;

use App\Events\Domain\ContactCreated;
use App\Exceptions\WhatsAppException;
use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\ChannelIdentity;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\Contacts\ContactService;
use App\Support\Phone;
use App\Support\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Agent-started chats on the channels other than WhatsApp. SMS can reach any phone number; Telegram, Messenger and
 * Instagram can only reach people who already wrote to that connection, and Messenger and Instagram only within
 * 24 hours of the customer's last message.
 */
class NewChatService
{
    /** Channels where only people who wrote first can be reached. */
    public const REPLY_ONLY = [Conversation::TELEGRAM, Conversation::MESSENGER, Conversation::INSTAGRAM];

    public function __construct(private ChannelAccess $access, private ConversationService $conversations) {}

    /**
     * The channels this member can start a chat on.
     *
     * @return array<int, array<string, mixed>>
     */
    public function channels(User $user): array
    {
        $keys = $this->access->restriction($user);
        $allowed = fn (string $key) => $keys === null || in_array($key, $keys, true);
        $business = Business::find(Tenant::idOrFail());
        $out = [];
        if ($allowed(ChannelAccess::WHATSAPP)) {
            $connected = (bool) ($business?->phone_number_id && $business->access_token);
            $on = $connected && $business->isWhatsappEnabled();
            $out[] = ['key' => ChannelAccess::WHATSAPP, 'channel' => Conversation::WHATSAPP, 'name' => 'WhatsApp', 'connection_id' => null,
                'reach' => 'any_number', 'can_start' => $on, 'reason' => $on ? null : ($connected ? 'This channel is switched off.' : 'WhatsApp is not connected.')];
        }
        foreach (ChannelConnection::query()->where('status', ChannelConnection::CONNECTED)->orderBy('type')->orderBy('name')->get() as $c) {
            if (! $allowed($c->id) || ! isset(Conversation::CHANNELS[$c->type])) {
                continue;
            }
            $out[] = ['key' => $c->id, 'channel' => $c->type, 'name' => (string) ($c->name ?: Conversation::CHANNELS[$c->type]), 'connection_id' => $c->id,
                'reach' => match ($c->type) {
                    Conversation::SMS => 'any_number', Conversation::EMAIL => 'any_email', default => 'existing_contacts'
                },
                'can_start' => $c->isEnabled(), 'reason' => $c->isEnabled() ? null : 'This channel is switched off.'];
        }

        return $out;
    }

    /** Contacts reachable on a connection (they wrote to it before), for the new chat picker. */
    public function reachableContacts(User $user, string $connectionId, ?string $search, int $limit = 20): Collection
    {
        $connection = $this->connection($user, $connectionId);
        $search = trim((string) $search);

        return Contact::query()
            ->whereIn('id', ChannelIdentity::query()->select('contact_id')->where('channel_connection_id', $connection->id))
            ->when($search !== '', function ($q) use ($search) {
                $digits = Phone::digits($search);
                $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")
                    ->when($digits !== '', fn ($d) => $d->orWhere('wa_id', 'like', "%{$digits}%")));
            })
            ->orderByDesc('last_message_at')->orderBy('name')->limit($limit)->get();
    }

    /**
     * Opens (or creates) the chat with a contact on a connection, optionally sending a first text.
     *
     * @return array{0: Conversation, 1: ?Message}
     */
    public function start(User $user, string $connectionId, array $data): array
    {
        $connection = $this->connection($user, $connectionId);
        if (! $connection->isEnabled()) {
            throw new WhatsAppException(Conversation::CHANNELS[$connection->type].' is switched off. Turn it on in Settings, Channels to start chats.', null, 409);
        }
        $contact = $this->contact($user, $connection, $data);
        if ($contact->is_blocked) {
            throw ValidationException::withMessages(['contact_id' => 'This contact is blocked. Unblock them to send messages.']);
        }
        $identity = ChannelIdentity::where('channel_connection_id', $connection->id)->where('contact_id', $contact->id)->latest('last_seen_at')->first();
        if (! $identity && $connection->type === Conversation::EMAIL) {
            $identity = $this->emailIdentity($connection, $contact);
        }
        if (! $identity) {
            if ($connection->type !== Conversation::SMS) {
                throw ValidationException::withMessages(['contact_id' => Conversation::CHANNELS[$connection->type].' only lets you message people who wrote to '
                    .($connection->name ?: 'this account').' first. Choose someone who has.']);
            }
            if (! $contact->wa_id) {
                throw ValidationException::withMessages(['contact_id' => 'This contact has no phone number. Add one first.']);
            }
            $identity = ChannelIdentity::firstOrCreate(['channel_connection_id' => $connection->id, 'external_id' => '+'.$contact->wa_id], ['contact_id' => $contact->id]);
            if ($identity->contact_id !== $contact->id) {
                throw ValidationException::withMessages(['contact_no' => 'This number already belongs to '.($identity->contact?->label() ?? 'another contact').'.']);
            }
        }

        $existing = Conversation::where('contact_id', $contact->id)->where('channel', $connection->type)->first();
        $text = trim((string) ($data['text'] ?? ''));
        if ($text !== '' && $existing && ! $existing->isWindowOpen()) {
            throw new WhatsAppException(Conversation::CHANNELS[$connection->type].' only allows messages for 24 hours after the customer\'s last message. '
                .'You can send again when '.$contact->label().' writes.', 131047, 409);
        }
        if ($text !== '' && ! $existing && in_array($connection->type, [Conversation::MESSENGER, Conversation::INSTAGRAM], true)) {
            throw new WhatsAppException(Conversation::CHANNELS[$connection->type].' only allows messages for 24 hours after the customer\'s last message.', 131047, 409);
        }

        // Replies on this channel go out through the connection the chat was started from.
        $identity->forceFill(['last_seen_at' => now()])->save();
        $conversation = $this->conversations->findOrCreateOnChannel($contact, $connection->type);
        $message = null;
        if ($text !== '') {
            $subject = $connection->type === Conversation::EMAIL ? trim((string) ($data['subject'] ?? '')) : '';
            $message = app(OutboundMessageService::class)->sendText($conversation, $text, $user, 'user', $subject !== '' ? ['payload' => ['email' => ['subject' => $subject]]] : []);
            if ($message->status !== 'failed') {
                $this->conversations->claimForSender($conversation->fresh(), $user);
            }
        }

        return [$conversation, $message];
    }

    private function connection(User $user, string $connectionId): ChannelConnection
    {
        $connection = ChannelConnection::query()->findOrFail($connectionId);
        if (! isset(Conversation::CHANNELS[$connection->type])) {
            abort(404, 'Channel not found.');
        }
        $keys = $this->access->restriction($user);
        if ($keys !== null && ! in_array($connection->id, $keys, true)) {
            abort(403, 'You don\'t have access to this channel.');
        }
        if ($connection->status !== ChannelConnection::CONNECTED) {
            throw new WhatsAppException(Conversation::CHANNELS[$connection->type].' is not connected any more. Connect it again in Settings, Channels.', null, 409);
        }

        return $connection;
    }

    private function contact(User $user, ChannelConnection $connection, array $data): Contact
    {
        if (! empty($data['contact_id'])) {
            return Contact::findOrFail($data['contact_id']);
        }
        if ($connection->type === Conversation::EMAIL) {
            return $this->emailContact($user, (string) ($data['email'] ?? ''), $data['name'] ?? null);
        }
        if ($connection->type !== Conversation::SMS) {
            throw ValidationException::withMessages(['contact_id' => 'Choose a contact who wrote to '.Conversation::CHANNELS[$connection->type].' before.']);
        }
        $waId = Phone::parse((string) $data['contact_no'], $data['country_code'] ?? null)['wa_id'];

        return Contact::where('wa_id', $waId)->first()
            ?? app(ContactService::class)->create(['contact_no' => $data['contact_no'], 'country_code' => $data['country_code'] ?? null, 'name' => $data['name'] ?? null,
                'source' => 'SMS', 'allow_campaign' => false], $user);
    }

    /** Email reaches any address: the contact with it, or a new contact. */
    private function emailContact(User $user, string $email, ?string $name): Contact
    {
        $email = mb_strtolower(trim($email));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['email' => 'Choose a contact or enter an email address.']);
        }
        $contact = Contact::whereRaw('LOWER(email) = ?', [$email])->orderBy('created_at')->first();
        if ($contact) {
            return $contact;
        }
        $contact = Contact::create(['name' => mb_substr(trim((string) $name) ?: ucfirst(strtok($email, '@')), 0, 255), 'email' => $email,
            'source' => app(ContactService::class)->ensureSource('Email'), 'allow_campaign' => false, 'created_by' => $user->id]);
        ContactCreated::dispatch($contact);

        return $contact;
    }

    /** The contact's address on a mailbox, made on first use. */
    private function emailIdentity(ChannelConnection $connection, Contact $contact): ChannelIdentity
    {
        $email = mb_strtolower(trim((string) $contact->email));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['contact_id' => 'This contact has no email address. Add one first.']);
        }
        $identity = ChannelIdentity::firstOrCreate(['channel_connection_id' => $connection->id, 'external_id' => $email], ['contact_id' => $contact->id]);
        if ($identity->contact_id !== $contact->id) {
            throw ValidationException::withMessages(['email' => 'This email address already belongs to '.($identity->contact?->label() ?? 'another contact').'.']);
        }

        return $identity;
    }
}
