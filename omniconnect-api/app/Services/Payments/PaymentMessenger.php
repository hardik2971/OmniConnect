<?php

namespace App\Services\Payments;

use App\Exceptions\WhatsAppException;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\Inbox\OutboundMessageService;
use App\Services\WhatsApp\WhatsAppCloudService;
use Illuminate\Support\Facades\Log;

/**
 * Thin adapter over the messaging core for everything Commerce sends to a customer:
 * text / interactive / template go through OutboundMessageService (persisted in the inbox);
 * a payment QR image goes through WhatsAppCloudService::sendMedia and is persisted here.
 */
class PaymentMessenger
{
    /** WhatsApp only accepts free-form messages inside the 24h customer-service window. */
    public static function canSend(?Conversation $conversation): bool
    {
        if (! $conversation) {
            return false;
        }
        if ($conversation->window_expires_at && $conversation->window_expires_at->isFuture()) {
            return true;
        }

        return $conversation->last_inbound_at !== null && $conversation->last_inbound_at->gt(now()->subDay());
    }

    public static function delivered(?Message $message): bool
    {
        return $message !== null && $message->status !== 'failed';
    }

    public function sendText(Conversation $conversation, string $text, ?User $sender = null, string $senderType = 'bot'): ?Message
    {
        try {
            return app(OutboundMessageService::class)->sendText($conversation, $text, $sender, $senderType);
        } catch (\Throwable $e) {
            Log::warning('[commerce] text send failed', ['conversation' => $conversation->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    public function sendInteractive(Conversation $conversation, array $interactive, ?User $sender = null, string $senderType = 'bot'): ?Message
    {
        try {
            return app(OutboundMessageService::class)->sendInteractive($conversation, $interactive, $sender, $senderType);
        } catch (\Throwable $e) {
            Log::warning('[commerce] interactive send failed', ['conversation' => $conversation->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    public function sendTemplate(Conversation $conversation, MessageTemplate $template, array $components, string $senderType = 'bot'): ?Message
    {
        try {
            return app(OutboundMessageService::class)->sendTemplate($conversation, $template, $components, null, $senderType);
        } catch (\Throwable $e) {
            Log::warning('[commerce] template send failed', ['conversation' => $conversation->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** Send an image by public URL (QR codes) and record it in the conversation. */
    public function sendImage(Conversation $conversation, string $link, ?string $caption, ?User $sender = null, string $senderType = 'bot'): ?Message
    {
        $conversation->loadMissing('contact');
        $business = Business::find($conversation->business_id);
        $to = $conversation->contact?->wa_id;
        if (! $business || (! $to && $conversation->isWhatsapp())) {
            return null;
        }

        if (! $conversation->isWhatsapp()) {
            return app(OutboundMessageService::class)->sendMedia($conversation, 'image', $link, $caption, $sender, $senderType);
        }

        $wamid = null;
        $status = 'sent';
        $errorMessage = null;
        try {
            $result = app(WhatsAppCloudService::class)->sendMedia($business, $to, 'image', $link, $caption);
            $wamid = $result['wamid'] ?? null;
        } catch (WhatsAppException $e) {
            $status = 'failed';
            $errorMessage = $e->getMessage();
        } catch (\Throwable $e) {
            $status = 'failed';
            $errorMessage = $e->getMessage();
        }

        $message = new Message([
            'conversation_id' => $conversation->id,
            'wamid' => $wamid,
            'direction' => 'outbound',
            'type' => 'image',
            'text' => $caption,
            'payload' => ['image' => ['link' => $link, 'caption' => $caption]],
            'sender_id' => $sender?->id,
            'sender_type' => $senderType,
            'status' => $status,
            'sent_at' => $status === 'sent' ? now() : null,
            'error_message' => $errorMessage,
        ]);
        $message->business_id = $conversation->business_id;
        $message->save();

        if ($status === 'sent') {
            Conversation::withoutGlobalScopes()->whereKey($conversation->id)->update([
                'last_message_at' => now(),
                'last_message_preview' => mb_substr($caption ?: '[image]', 0, 255),
            ]);
        }

        return $message;
    }
}
