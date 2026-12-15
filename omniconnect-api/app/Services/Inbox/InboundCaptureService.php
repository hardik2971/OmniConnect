<?php

namespace App\Services\Inbox;

use App\Models\AdLead;
use App\Models\BotNode;
use App\Models\Message;
use App\Models\WhatsappFlow;
use App\Models\WhatsappFlowSubmission;
use Illuminate\Support\Str;

/** Keeps what an inbound message carries besides its text: the ad it came from, and form answers. */
class InboundCaptureService
{
    public function capture(Message $message, string $contactId): void
    {
        $payload = $message->payload ?? [];
        if (is_array($payload['referral'] ?? null)) {
            $this->lead($message, $contactId, $payload['referral']);
        }
        if (isset($payload['interactive']['nfm_reply'])) {
            $this->submission($message, $contactId, $payload);
        }
    }

    private function lead(Message $message, string $contactId, array $referral): void
    {
        $text = fn (string $key, int $max) => is_scalar($referral[$key] ?? null) ? mb_substr((string) $referral[$key], 0, $max) : null;
        // The link is shown as a link to the team: keep web addresses only.
        $url = fn (string $key) => ($u = $text($key, 2048)) && preg_match('#^https?://#i', $u) ? $u : null;
        AdLead::firstOrCreate(['message_id' => $message->id], [
            'contact_id' => $contactId,
            'conversation_id' => $message->conversation_id,
            'source_type' => ($referral['source_type'] ?? 'ad') === 'post' ? 'post' : 'ad',
            'source_id' => $text('source_id', 64),
            'source_url' => $url('source_url'),
            'headline' => $text('headline', 255),
            'body' => $text('body', 2000),
            'media_type' => $text('media_type', 16),
            'media_url' => $url('image_url') ?? $url('video_url') ?? $url('thumbnail_url'),
            'ctwa_clid' => $text('ctwa_clid', 255),
            'referred_at' => $message->created_at,
        ]);
    }

    private function submission(Message $message, string $contactId, array $payload): void
    {
        $answers = $payload['interactive']['flow_response'] ?? [];
        $answers = is_array($answers) ? $answers : [];
        $token = is_string($answers['flow_token'] ?? null) ? $answers['flow_token'] : '';
        unset($answers['flow_token']);
        WhatsappFlowSubmission::firstOrCreate(['message_id' => $message->id], [
            'whatsapp_flow_id' => $this->flowId($message, $payload, $token),
            'contact_id' => $contactId,
            'conversation_id' => $message->conversation_id,
            'answers' => $answers,
            'is_test' => str_starts_with($token, 'test.'),
            'submitted_at' => $message->created_at,
        ]);
    }

    /** The form is known from the message being answered, else from the token we sent with it. */
    private function flowId(Message $message, array $payload, string $token): ?string
    {
        $asked = isset($payload['reply_to_id']) ? Message::find($payload['reply_to_id']) : null;
        if ($metaId = data_get($asked?->payload, 'interactive.action.parameters.flow_id')) {
            if ($id = WhatsappFlow::where('meta_flow_id', (string) $metaId)->value('id')) {
                return $id;
            }
        }
        $parts = explode('.', $token);
        if (in_array($parts[0], ['test', 'inbox'], true) && Str::isUuid($parts[1] ?? '')) {
            return WhatsappFlow::whereKey($parts[1])->value('id');
        }
        if (Str::isUuid($parts[1] ?? '')) { // chatbot: session.node.uuid
            $id = BotNode::whereKey($parts[1])->value('whatsapp_flow_id');

            return $id ? WhatsappFlow::whereKey($id)->value('id') : null;
        }

        return null;
    }
}
