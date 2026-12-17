<?php

namespace App\Services\Channels;

use App\Events\Domain\ContactCreated;
use App\Events\Realtime\MessageStatusChanged;
use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\ChannelIdentity;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\MediaUpload;
use App\Models\Message;
use App\Services\Campaigns\CampaignStatsService;
use App\Services\Contacts\ContactService;
use App\Services\Inbox\ConversationService;
use App\Services\Inbox\InboundMessageService;
use App\Services\Inbox\UploadService;
use App\Support\Phone;
use App\Support\Realtime;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mime\MimeTypes;

/** Puts what customers write on Telegram, SMS, Messenger and Instagram into the inbox. */
class ChannelInboundService
{
    public function __construct(
        private ConversationService $conversations,
        private InboundMessageService $inbound,
        private ContactService $contacts,
        private UploadService $uploads,
    ) {}

    public function handle(ChannelConnection $c, array $payload): void
    {
        foreach (Channels::driver($c->type)->events($c, $payload) as $event) {
            match ($event['kind']) {
                'status' => $this->status($c, $event),
                'read' => $this->read($c, $event),
                default => $this->message($c, $event),
            };
        }
    }

    private function message(ChannelConnection $c, array $e): void
    {
        $from = (string) ($e['from'] ?? '');
        if ($from === '') {
            return;
        }
        // Services repeat a delivery they think was lost, and two can arrive together.
        Cache::lock('channel-in:'.$c->id.':'.$from, 60)->block(20, function () use ($c, $e, $from) {
            $key = Channels::messageKey($c->id, $from, (string) $e['id']);
            if (Message::where('wamid', $key)->exists()) {
                return;
            }
            $identity = $this->identity($c, $from, $e);
            [$conversation, $isNew] = $this->conversations->openForInbound($identity->contact, $c->type);
            $attrs = $this->attributes($c, $conversation, $e);
            if (! empty($e['reply_to'])) {
                $attrs['reply_to_wamid'] = Channels::messageKey($c->id, $from, (string) $e['reply_to']);
            }
            $at = empty($e['at']) ? now() : Carbon::createFromTimestamp((int) $e['at'])->min(now());
            $this->inbound->store(Business::findOrFail($c->business_id), $identity->contact, $conversation, $isNew, ['wamid' => $key] + $attrs, $at, $c->isEnabled());
            $identity->update(['last_seen_at' => now()]);
            $c->forceFill(['last_inbound_at' => now()])->save();
        });
    }

    private function attributes(ChannelConnection $c, Conversation $conversation, array $e): array
    {
        if ($choice = $this->choice($conversation, $e, $c->type === Conversation::SMS)) {
            return ['type' => 'interactive', 'text' => $choice['title'], 'payload' => [
                'interactive' => ['type' => 'button_reply', 'reply' => $choice, 'button_reply' => $choice], 'button_reply' => $choice,
            ]];
        }
        $text = trim((string) ($e['text'] ?? ''));
        if (! empty($e['location'])) {
            return ['type' => 'location', 'text' => $e['location']['name'] ?? null, 'payload' => ['location' => $e['location']]];
        }
        if (! empty($e['media'])) {
            $upload = $this->file($c, $e['media']);

            return $upload
                ? ['type' => $upload->media_type, 'text' => $text !== '' ? $text : null, 'media_id' => $upload->id]
                : ['type' => 'text', 'text' => trim($text."\n[A file that could not be saved]")];
        }

        return ['type' => 'text', 'text' => $text !== '' ? $text : '[This kind of message can\'t be shown here]'];
    }

    /** The button a customer pressed, or the number they answered to a list of choices sent by SMS. */
    private function choice(Conversation $c, array $e, bool $byNumber): ?array
    {
        if (! empty($e['option'])) {
            [$id, $n] = array_pad(explode(':', $e['option'], 2), 2, null);
            $sent = $n === null ? null : Message::where('conversation_id', $c->id)->where('direction', 'outbound')->whereKey($id)->first();

            return $sent ? Channels::options($sent->payload)[(int) $n] ?? null : null;
        }
        $answer = mb_strtolower(trim((string) ($e['text'] ?? ''), " .)\t\r\n"));
        if (! $byNumber || $answer === '' || ! empty($e['media'])) {
            return null;
        }
        $last = Message::visibleIn($c)->where('direction', 'outbound')->where('type', '!=', 'system')->where('status', '!=', 'failed')->latest('created_at')->first();
        foreach (Channels::options($last?->payload) as $i => $option) {
            if ($answer === (string) ($i + 1) || $answer === mb_strtolower($option['title'])) {
                return $option;
            }
        }

        return null;
    }

    private function identity(ChannelConnection $c, string $from, array $e): ChannelIdentity
    {
        $identity = ChannelIdentity::with('contact')->where('channel_connection_id', $c->id)->where('external_id', $from)->first();
        if ($identity?->contact) {
            return $identity;
        }
        $label = Conversation::CHANNELS[$c->type];
        $phone = Phone::digits($e['phone'] ?? null);
        // A text message joins the contact who already has this number.
        $contact = $phone !== '' ? Contact::where('wa_id', $phone)->first() : null;
        if (! $contact) {
            $name = ($e['name'] ?? null) ?: rescue(fn () => Channels::driver($c->type)->customerName($c, $from), report: false)
                ?: ($phone !== '' ? '+'.$phone : $label.' customer '.strtoupper(substr($from, -4)));
            $number = [];
            if (strlen($phone) >= 8) { // a short code is not a number to call back
                [$code, $national] = Phone::split($phone);
                $number = ['wa_id' => $phone, 'country_code' => $code, 'phone' => $national];
            }
            $contact = Contact::create([
                'name' => mb_substr($name, 0, 255), 'source' => $this->contacts->ensureSource($label),
                'allow_campaign' => false, // writing here is not a yes to WhatsApp marketing
            ] + $number);
            ContactCreated::dispatch($contact);
        }
        $identity = ChannelIdentity::create(['channel_connection_id' => $c->id, 'external_id' => $from, 'contact_id' => $contact->id,
            'username' => isset($e['username']) ? mb_substr($e['username'], 0, 100) : null, 'last_seen_at' => now()]);

        return $identity->setRelation('contact', $contact);
    }

    private function file(ChannelConnection $c, array $media): ?MediaUpload
    {
        $tmp = tempnam(sys_get_temp_dir(), 'chn');
        try {
            [$bytes, $mime] = Channels::driver($c->type)->download($c, $media) ?? [null, null];
            if ($bytes === null || $bytes === '') {
                return null;
            }
            file_put_contents($tmp, $bytes);
            $detected = mime_content_type($tmp) ?: 'application/octet-stream';
            $extension = pathinfo((string) ($media['name'] ?? ''), PATHINFO_EXTENSION) ?: (MimeTypes::getDefault()->getExtensions($detected)[0] ?? '');
            $name = ($media['name'] ?? '') ?: $media['type'].($extension ? '.'.$extension : '');
            $file = new UploadedFile($tmp, $name, $mime ? strtok($mime, ';') : null, null, true);
            try {
                return $this->uploads->store($file, null, null, 'channels');
            } catch (ValidationException) {
                return $this->uploads->store($file, 'document', null, 'channels'); // e.g. a picture in a format WhatsApp doesn't have
            }
        } catch (\Throwable $e) {
            Log::warning('Could not save a file from a channel', ['connection_id' => $c->id, 'error' => $e->getMessage()]);

            return null;
        } finally {
            @unlink($tmp);
        }
    }

    private function status(ChannelConnection $c, array $e): void
    {
        $q = Message::where('direction', 'outbound')->where('created_at', '>', now()->subDays(7));
        // An SMS report doesn't name the customer, so its id is looked for at the end of the key.
        $m = empty($e['from'])
            ? $q->where('wamid', 'like', substr($c->id, 0, 8).':%:'.addcslashes($e['id'], '%_\\'))->first()
            : $q->where('wamid', Channels::messageKey($c->id, $e['from'], $e['id']))->first();
        if ($m) {
            $this->advance($m, $e['status'], $e['error'] ?? null);
        }
    }

    private function read(ChannelConnection $c, array $e): void
    {
        $identity = ChannelIdentity::where('channel_connection_id', $c->id)->where('external_id', $e['from'])->first();
        $conversation = $identity ? Conversation::where('contact_id', $identity->contact_id)->where('channel', $c->type)->first() : null;
        if (! $conversation) {
            return;
        }
        $until = empty($e['at']) ? now() : Carbon::createFromTimestamp((int) $e['at'] + 1);
        Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')->where('type', '!=', 'system')->whereIn('status', ['sent', 'delivered'])
            ->where('created_at', '<=', $until)->latest('created_at')->limit(200)->get()->each(fn ($m) => $this->advance($m, 'read'));
    }

    private function advance(Message $m, string $status, ?string $error = null): void
    {
        $from = ['delivered' => ['pending', 'sent'], 'read' => ['sent', 'delivered'], 'failed' => ['pending', 'sent']][$status];
        if (! in_array($m->status, $from, true)) {
            return;
        }
        $m->update(['status' => $status] + match ($status) {
            'failed' => ['error_code' => 'NOT_DELIVERED', 'error_message' => $error],
            'read' => ['read_at' => now(), 'delivered_at' => $m->delivered_at ?? now()],
            default => ['delivered_at' => now()],
        });
        Realtime::emit(new MessageStatusChanged($m->business_id, ['conversation_id' => $m->conversation_id, 'message_id' => $m->id, 'status' => $status, 'error_message' => $error]));
        if ($m->sender_type === 'campaign') {
            // Delivered / read / failed on a campaign's recipient row; a failure lets the campaign try its next channel.
            app(CampaignStatsService::class)->syncFromMessage($m, $status);
        }
    }
}
