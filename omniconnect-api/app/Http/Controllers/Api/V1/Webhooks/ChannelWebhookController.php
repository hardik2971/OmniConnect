<?php

namespace App\Http\Controllers\Api\V1\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\Inbox\ProcessChannelEvent;
use App\Models\ChannelConnection;
use App\Models\Conversation;
use App\Services\Ads\MetaLeadFormService;
use App\Services\Channels\ChannelDriver;
use App\Services\Channels\SmsDriver;
use App\Services\Social\Comments\CommentAutomationService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Messages arriving from Telegram and Twilio (one address per connection) and from Meta (one for the whole app). */
class ChannelWebhookController extends Controller
{
    public function receive(Request $request, string $id): Response
    {
        $c = ChannelConnection::withoutGlobalScopes()->where('status', ChannelConnection::CONNECTED)
            ->whereIn('type', [Conversation::TELEGRAM, Conversation::SMS])->find($id);
        if (! $c) {
            return ApiResponse::error('Unknown channel.', 404);
        }
        $raw = $request->getContent();
        if ($c->type === Conversation::SMS) {
            // Read from the raw body: Laravel trims fields, and the signature covers them as sent.
            parse_str($raw, $payload);
            $genuine = hash_equals(SmsDriver::signature($c->secret('auth_token'), ChannelDriver::webhookUrl($c), $payload), (string) $request->header('X-Twilio-Signature'));
        } else {
            $payload = json_decode($raw, true);
            $genuine = $c->secret('secret') !== '' && hash_equals($c->secret('secret'), (string) $request->header('X-Telegram-Bot-Api-Secret-Token'));
        }
        if (! $genuine) {
            return ApiResponse::error('Invalid signature.', 401);
        }
        if (is_array($payload) && $payload) {
            ProcessChannelEvent::dispatch($c->business_id, $c->id, $payload);
        }

        return $c->type === Conversation::SMS
            ? response('<?xml version="1.0" encoding="UTF-8"?><Response></Response>', 200)->header('Content-Type', 'text/xml')
            : ApiResponse::success(null, 'OK');
    }

    public function meta(Request $request): Response
    {
        $secret = (string) config('services.meta.app_secret');
        if ($secret === '') {
            return ApiResponse::error('Webhook signature verification is not configured (META_APP_SECRET).', 503);
        }
        $raw = $request->getContent();
        if (! hash_equals('sha256='.hash_hmac('sha256', $raw, $secret), (string) $request->header('X-Hub-Signature-256'))) {
            return ApiResponse::error('Invalid webhook signature.', 401);
        }
        $payload = json_decode($raw, true);
        $type = ['page' => Conversation::MESSENGER, 'instagram' => Conversation::INSTAGRAM][$payload['object'] ?? ''] ?? null;
        foreach ($type ? ($payload['entry'] ?? []) : [] as $entry) {
            if (! empty($entry['changes']) && is_array($entry['changes'])) {
                CommentAutomationService::route($type, $entry); // comments on posts: Comment to DM
                if ($type === Conversation::MESSENGER) {
                    MetaLeadFormService::route($entry); // Instant Form leads of lead ads
                }
            }
            $c = empty($entry['messaging']) ? null : ChannelConnection::withoutGlobalScopes()->where('type', $type)
                ->where('external_id', (string) ($entry['id'] ?? ''))->where('status', ChannelConnection::CONNECTED)->first();
            if ($c) {
                ProcessChannelEvent::dispatch($c->business_id, $c->id, $entry);
            }
        }

        return ApiResponse::success(null, 'OK');
    }
}
