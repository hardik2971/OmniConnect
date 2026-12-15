<?php

namespace App\Jobs\Connectors;

use App\Models\ConnectorWebhook;
use App\Models\ConnectorWebhookLog;
use App\Support\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * POSTs one outgoing connector webhook delivery, signed with the webhook secret:
 *   X-OmniConnect-Event, X-OmniConnect-Delivery (log id), X-OmniConnect-Timestamp,
 *   X-OmniConnect-Signature: sha256=<hex HMAC-SHA256(secret, "<timestamp>.<raw body>")>
 * Up to 3 attempts with backoff; every attempt updates the delivery log row.
 */
class DeliverConnectorWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const MAX_ATTEMPTS = 3;

    private const MAX_RESPONSE_BODY = 5000;

    /** Seconds before attempt 2 and 3. */
    public array $backoffSchedule = [30, 120];

    public int $tries = self::MAX_ATTEMPTS;

    public int $timeout = 30;

    public function __construct(public string $businessId, public string $webhookId, public string $logId) {}

    public static function sign(string $secret, string $timestamp, string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /**
     * One signed POST of the log's payload to the hook; records status/response on the log row.
     * Also used synchronously by the dashboard "Send test" action. Returns the HTTP status (null on network error).
     */
    public static function attempt(ConnectorWebhook $hook, ConnectorWebhookLog $log, int $attempt = 1): ?int
    {
        $body = json_encode($log->request_payload ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $timestamp = (string) time();
        $statusCode = null;
        $started = microtime(true);
        try {
            $response = Http::timeout(15)->connectTimeout(5)
                ->withHeaders([
                    'User-Agent' => 'OmniConnect-Webhooks/1.0',
                    'X-OmniConnect-Event' => $log->event_type,
                    'X-OmniConnect-Delivery' => $log->id,
                    'X-OmniConnect-Timestamp' => $timestamp,
                    'X-OmniConnect-Signature' => self::sign((string) $hook->secret, $timestamp, $body),
                ])
                ->withBody($body, 'application/json')
                ->post($hook->url);
            $statusCode = $response->status();
            $responseBody = mb_substr($response->body(), 0, self::MAX_RESPONSE_BODY);
        } catch (\Throwable $e) {
            $responseBody = mb_substr($e->getMessage(), 0, self::MAX_RESPONSE_BODY);
        }

        $log->update([
            'status_code' => $statusCode,
            'response_body' => $responseBody,
            'response_time_ms' => (int) round((microtime(true) - $started) * 1000),
            'retries_count' => max(0, $attempt - 1),
            'last_attempt_at' => now(),
        ]);

        return $statusCode;
    }

    public function handle(): void
    {
        Tenant::run($this->businessId, function () {
            $log = ConnectorWebhookLog::query()->find($this->logId);
            $hook = ConnectorWebhook::query()->find($this->webhookId);
            if (! $log) {
                return;
            }
            if (! $hook) {
                $log->update(['response_body' => 'Webhook was deleted before delivery.', 'last_attempt_at' => now()]);

                return;
            }

            $attempt = $this->attempts();
            $statusCode = self::attempt($hook, $log, $attempt);
            $ok = $statusCode !== null && $statusCode >= 200 && $statusCode < 300;
            Log::info('[connector-webhook] delivered', ['business_id' => $this->businessId, 'webhook_id' => $hook->id,
                'event' => $log->event_type, 'status' => $statusCode, 'attempt' => $attempt, 'ok' => $ok]);

            if (! $ok && $attempt < self::MAX_ATTEMPTS) {
                $this->release($this->backoffSchedule[$attempt - 1] ?? 120);
            }
        });
    }
}
