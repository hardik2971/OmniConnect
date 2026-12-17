<?php

namespace App\Services\Inbox;

use App\Events\Domain\InboundMessageReceived;
use App\Events\Realtime\MessageCreated;
use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\TeamUser;
use App\Services\Notifications\NotificationService;
use App\Support\Realtime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/** What happens when a customer writes, on any channel: save, count as unread, notify, run automations, away message. */
class InboundMessageService
{
    public function __construct(
        private ConversationService $conversations,
        private MessageFormatter $formatter,
        private NotificationService $notifications,
    ) {}

    /** @param  array  $attrs  Message attributes (type, text, media_id, payload, wamid, …) */
    public function store(Business $business, Contact $contact, Conversation $conversation, bool $isNew, array $attrs, Carbon $at, bool $automate = true): Message
    {
        $message = new Message($attrs + ['conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'contact', 'status' => 'received']);
        $message->business_id = $business->id;
        $message->created_at = $at;
        $message->save();

        try {
            app(InboundCaptureService::class)->capture($message, $contact->id);
        } catch (\Throwable $e) {
            Log::warning('Could not store the ad or form details of a message', ['message_id' => $message->id, 'error' => $e->getMessage()]);
        }

        $conversation->forceFill([
            'unread_count' => $conversation->unread_count + 1,
            'last_message_at' => $at,
            'last_message_preview' => MessageFormatter::preview($message->type, $message->text),
        ])->save();
        $this->conversations->recordInbound($conversation, $at);
        $contact->forceFill(['last_message_at' => $at])->saveQuietly();

        Realtime::emit(new MessageCreated($business->id, [
            'conversation_id' => $conversation->id,
            'message' => $this->formatter->formatOne($message),
        ]));
        $this->conversations->broadcast($conversation);

        $this->notifyTeam($business, $conversation->fresh(), $contact, $message, $isNew);

        InboundMessageReceived::dispatch($message, $automate);

        if ($automate) { // a switched-off channel sends nothing, the away message included
            try {
                app(BusinessHoursService::class)->maybeSendAwayMessage($conversation->fresh(), $message);
            } catch (\Throwable $e) {
                Log::warning('Away message failed', ['error' => $e->getMessage()]);
            }
        }

        return $message;
    }

    private function notifyTeam(Business $business, Conversation $c, Contact $contact, Message $message, bool $isNew): void
    {
        if ($contact->muted_at) {
            return;
        }
        $title = ($isNew ? 'New chat from ' : 'New message from ').$contact->label();
        $data = ['conversation_id' => $c->id, 'message_id' => $message->id, 'event' => $isNew ? 'chat_initiated' : 'msg_received'];

        if ($c->assignee_id) {
            $recipients = [$c->assignee_id];
        } else {
            $teamIds = $c->teams()->pluck('teams.id')->all() ?: array_filter([$c->team_id]);
            $recipients = $teamIds ? TeamUser::whereIn('team_id', $teamIds)->pluck('user_id')->unique()->values()->all() : [];
            if (! $recipients) {
                if ($c->is_bot_active && ! $isNew) {
                    return; // the bot is handling it; agents see it in the inbox
                }
                $recipients = BusinessUser::where('business_id', $business->id)->where('is_active', true)->whereNotNull('accepted_at')->pluck('user_id')->all();
            }
        }
        $recipients = app(ChannelAccess::class)->filterUsers($c, $recipients); // teammates limited to other channels aren't told
        if ($recipients) {
            $this->notifications->notify($business->id, $recipients, 'conversation', $title, MessageFormatter::preview($message->type, $message->text), $data);
        }
    }
}
