<?php

namespace App\Http\Controllers\Api\V1\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\Inbox\ProcessWhatsAppWebhook;
use App\Models\WhatsappWebhookEvent;
use App\Support\ApiResponse;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Meta WhatsApp Cloud API webhook.
 *  GET  — subscription handshake (hub.verify_token must equal WHATSAPP_WEBHOOK_VERIFY_TOKEN).
 *  POST — X-Hub-Signature-256 (HMAC-SHA256 of the raw body with META_APP_SECRET) is required. The event is
 *         stored once (payload hash) and processed by a queued job, so Meta always gets a fast 200.
 *         Signature checking is skipped only when APP_ENV=local and no app secret is configured.
 */
class WhatsAppWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        $expected = (string) config('services.meta.webhook_verify_token');
        $mode = $request->query('hub_mode', $request->query('hub.mode'));
        $token = (string) $request->query('hub_verify_token', $request->query('hub.verify_token', ''));
        $challenge = (string) $request->query('hub_challenge', $request->query('hub.challenge', ''));

        if ($expected === '') {
            return ApiResponse::error('Webhook verify token is not configured (WHATSAPP_WEBHOOK_VERIFY_TOKEN).', 503);
        }
        if ($mode === 'subscribe' && hash_equals($expected, $token)) {
            return response($challenge, 200)->header('Content-Type', 'text/plain');
        }

        return ApiResponse::error('Webhook verification failed.', 403);
    }

    public function receive(Request $request): Response
    {
        $raw = $request->getContent();
        $secret = (string) config('services.meta.app_secret');

        if ($secret !== '') {
            $header = (string) $request->header('X-Hub-Signature-256', '');
            $expected = 'sha256='.hash_hmac('sha256', $raw, $secret);
            if ($header === '' || ! hash_equals($expected, $header)) {
                Log::warning('WhatsApp webhook rejected: bad signature');

                return ApiResponse::error('Invalid webhook signature.', 401);
            }
        } elseif (! app()->environment('local')) {
            return ApiResponse::error('Webhook signature verification is not configured (META_APP_SECRET).', 503);
        }

        $payload = json_decode($raw, true);
        if (! is_array($payload) || ($payload['object'] ?? null) !== 'whatsapp_business_account') {
            return ApiResponse::success(['ignored' => true], 'Ignored');
        }

        try {
            $event = WhatsappWebhookEvent::create([
                'payload_hash' => hash('sha256', $raw),
                'payload' => $payload,
                'status' => 'pending',
            ]);
        } catch (QueryException $e) {
            // Unique payload hash: Meta re-delivered an event we already have.
            return ApiResponse::success(['duplicate' => true], 'Already received');
        }

        ProcessWhatsAppWebhook::dispatch($event->id);

        return ApiResponse::success(['received' => true], 'Received');
    }
}
