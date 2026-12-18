<?php

namespace App\Services\WhatsApp;

use App\Exceptions\WhatsAppException;
use App\Models\Business;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * WhatsApp Cloud API (Meta Graph) client. Every outbound Meta call for a business goes through here.
 * Send methods return ['wamid' => ?string, 'response' => array] or throw WhatsAppException.
 */
class WhatsAppCloudService
{
    public function baseUrl(): string
    {
        return rtrim((string) config('services.meta.graph_url', 'https://graph.facebook.com'), '/').'/'.config('services.meta.graph_version', 'v23.0');
    }

    public function sendText(Business $b, string $to, string $body, ?string $replyToWamid = null): array
    {
        $payload = [
            'type' => 'text',
            'text' => ['body' => $body, 'preview_url' => (bool) preg_match('~https?://\S~i', $body)],
        ];

        return $this->sendMessage($b, $to, $payload, $replyToWamid);
    }

    /** @param  array  $components  Meta send components ([{ type: body, parameters: [...] }, …]) */
    public function sendTemplate(Business $b, string $to, string $name, string $language, array $components = []): array
    {
        $template = ['name' => $name, 'language' => ['code' => $language]];
        if ($components) {
            $template['components'] = array_values($components);
        }

        return $this->sendMessage($b, $to, ['type' => 'template', 'template' => $template]);
    }

    /** $linkOrMediaId: an https URL (sent as link) or a Meta media id. */
    public function sendMedia(Business $b, string $to, string $type, string $linkOrMediaId, ?string $caption = null, ?string $filename = null): array
    {
        $type = strtolower($type);
        if (! in_array($type, ['image', 'video', 'audio', 'document', 'sticker'], true)) {
            throw new WhatsAppException("Unsupported media type \"{$type}\".", null, 422);
        }
        $media = preg_match('~^https?://~i', $linkOrMediaId) ? ['link' => $linkOrMediaId] : ['id' => $linkOrMediaId];
        if ($caption !== null && $caption !== '' && in_array($type, ['image', 'video', 'document'], true)) {
            $media['caption'] = $caption;
        }
        if ($type === 'document' && $filename) {
            $media['filename'] = $filename;
        }

        return $this->sendMessage($b, $to, ['type' => $type, $type => $media]);
    }

    /** $interactive: Meta interactive object ({ type: button|list|cta_url|flow|product…, body, action, … }). */
    public function sendInteractive(Business $b, string $to, array $interactive): array
    {
        return $this->sendMessage($b, $to, ['type' => 'interactive', 'interactive' => $interactive]);
    }

    public function sendReaction(Business $b, string $to, string $wamid, string $emoji): array
    {
        return $this->sendMessage($b, $to, ['type' => 'reaction', 'reaction' => ['message_id' => $wamid, 'emoji' => $emoji]]);
    }

    /** Read receipt (optionally with the typing indicator) for an inbound message. */
    public function markRead(Business $b, string $wamid, bool $typing = false): array
    {
        $payload = ['messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => $wamid];
        if ($typing) {
            $payload['typing_indicator'] = ['type' => 'text'];
        }

        return $this->graph($b, 'POST', $this->phoneNumberId($b).'/messages', $payload);
    }

    /** Uploads bytes to /{phone}/media and returns the Meta media id. */
    public function uploadMedia(Business $b, string $contents, string $mime, string $filename): string
    {
        $token = $this->token($b);
        try {
            $response = Http::withToken($token)->timeout(120)
                ->attach('file', $contents, $filename, ['Content-Type' => $mime])
                ->post($this->baseUrl().'/'.$this->phoneNumberId($b).'/media', ['messaging_product' => 'whatsapp', 'type' => $mime]);
        } catch (ConnectionException) {
            throw new WhatsAppException('Could not reach WhatsApp to upload the media.', null, 502);
        }
        $data = $this->decode($response, 'WhatsApp rejected the media upload.');
        if (empty($data['id'])) {
            throw new WhatsAppException('WhatsApp did not return a media id.', null, 502);
        }

        return (string) $data['id'];
    }

    /** Downloads inbound media by Meta media id → ['contents' => bytes, 'mime_type' => string, 'size' => int]. */
    public function downloadMedia(Business $b, string $mediaId): array
    {
        $meta = $this->graph($b, 'GET', $mediaId);
        if (empty($meta['url'])) {
            throw new WhatsAppException('WhatsApp did not return a download URL for this media.', null, 404);
        }
        try {
            $file = Http::withToken($this->token($b))->timeout(120)->get($meta['url']);
        } catch (ConnectionException) {
            throw new WhatsAppException('Could not reach WhatsApp to download the media.', null, 502);
        }
        if ($file->failed()) {
            throw new WhatsAppException('WhatsApp media is no longer available.', null, 404);
        }

        return [
            'contents' => $file->body(),
            'mime_type' => $meta['mime_type'] ?? $file->header('Content-Type') ?: 'application/octet-stream',
            'size' => (int) ($meta['file_size'] ?? strlen($file->body())),
        ];
    }

    /**
     * Generic Graph call with the business token. $path is relative to the versioned base
     * (e.g. "{phone_number_id}/messages", "{waba_id}/message_templates"). GET payloads go in the query string,
     * POST/DELETE payloads in a JSON body (put DELETE query params in $path).
     */
    public function graph(Business $b, string $method, string $path, array $payload = []): array
    {
        // A switched-off number sends nothing (read receipts, which carry a status, are not messages).
        if (strtoupper($method) === 'POST' && str_ends_with(rtrim($path, '/'), '/messages') && ! isset($payload['status'])) {
            self::assertCanSend($b);
        }

        return $this->graphWithToken($this->token($b), $method, $path, $payload);
    }

    /** Same as graph() with an explicit token (embedded signup, app tokens). */
    public function graphWithToken(string $token, string $method, string $path, array $payload = [], string $fallback = 'WhatsApp rejected the request.'): array
    {
        $method = strtoupper($method);
        $url = preg_match('~^https?://~', $path) ? $path : $this->baseUrl().'/'.ltrim($path, '/');
        $request = Http::withToken($token)->acceptJson()->timeout(30);
        try {
            $response = match ($method) {
                'GET' => $request->get($url, $payload),
                'DELETE' => $payload ? $request->send('DELETE', $url, ['json' => $payload]) : $request->delete($url),
                default => $request->send($method, $url, $payload ? ['json' => $payload] : []),
            };
        } catch (ConnectionException) {
            throw new WhatsAppException('Could not reach WhatsApp. Please try again.', null, 502);
        }

        return $this->decode($response, $fallback);
    }

    public const SWITCHED_OFF_MESSAGE = 'WhatsApp is switched off. Turn it on in Settings, Channels to send.';

    /** @throws WhatsAppException when the business switched its WhatsApp number off */
    public static function assertCanSend(Business $b): void
    {
        if (! $b->isWhatsappEnabled()) {
            throw new WhatsAppException(self::SWITCHED_OFF_MESSAGE, null, 409);
        }
    }

    public function token(Business $b): string
    {
        $token = $b->access_token;
        if (! $token) {
            throw WhatsAppException::notConnected();
        }

        return (string) $token;
    }

    public function phoneNumberId(Business $b): string
    {
        if (! $b->phone_number_id) {
            throw WhatsAppException::notConnected();
        }

        return (string) $b->phone_number_id;
    }

    private function sendMessage(Business $b, string $to, array $body, ?string $replyToWamid = null): array
    {
        $payload = ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => preg_replace('/\D+/', '', $to)] + $body;
        if ($replyToWamid) {
            $payload['context'] = ['message_id' => $replyToWamid];
        }

        $response = $this->graph($b, 'POST', $this->phoneNumberId($b).'/messages', $payload);

        return ['wamid' => $response['messages'][0]['id'] ?? null, 'response' => $response];
    }

    private function decode(Response $response, string $fallback): array
    {
        $data = $response->json();
        if (! is_array($data)) {
            $data = [];
        }
        if ($response->failed() || isset($data['error'])) {
            throw WhatsAppException::fromResponse($data, $response->status(), $fallback);
        }

        return $data;
    }
}
