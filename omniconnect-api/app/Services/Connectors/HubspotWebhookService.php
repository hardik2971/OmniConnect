<?php

namespace App\Services\Connectors;

use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * HubSpot webhook / workflow-action signature verification and contact event processing.
 * v3: base64(HMAC-SHA256(client_secret, METHOD + URI + rawBody + timestamp)) in X-HubSpot-Signature-v3,
 * timestamp (ms) in X-HubSpot-Request-Timestamp, rejected when older than 5 minutes.
 * v1 fallback: hex sha256(client_secret + rawBody) in X-HubSpot-Signature.
 */
class HubspotWebhookService
{
    private const MAX_AGE_MS = 300000;

    public function __construct(private HubspotService $oauth, private HubspotSyncService $sync) {}

    /** @param  string|null  $configuredUri  public URL HubSpot signed (behind proxies the request URL differs) */
    public function verifySignature(Request $request, ?string $configuredUri = null): bool
    {
        $secret = (string) config('services.hubspot.client_secret');
        $body = $request->getContent();
        if ($secret === '') {
            return false;
        }

        $v3 = (string) $request->header('X-HubSpot-Signature-v3', '');
        $ts = (string) $request->header('X-HubSpot-Request-Timestamp', '');
        if ($v3 !== '' && $ts !== '') {
            if (! ctype_digit($ts) || abs((int) (microtime(true) * 1000) - (int) $ts) > self::MAX_AGE_MS) {
                return false;
            }
            $uris = array_unique(array_filter([$configuredUri, $request->fullUrl(), rawurldecode($request->fullUrl())]));
            foreach ($uris as $uri) {
                $expected = base64_encode(hash_hmac('sha256', $request->method().$uri.$body.$ts, $secret, true));
                if (hash_equals($expected, $v3)) {
                    return true;
                }
            }

            return false;
        }

        $v1 = (string) $request->header('X-HubSpot-Signature', '');
        if ($v1 !== '') {
            return hash_equals(hash('sha256', $secret.$body), $v1);
        }

        return false;
    }

    /** Creation/property change → pull; deletion → remove local counterpart. Per-event isolation. */
    public function processEvents(array $events): void
    {
        foreach ($events as $ev) {
            try {
                if (! is_array($ev) || empty($ev['portalId']) || ! isset($ev['objectId'])) {
                    continue;
                }
                $businessId = $this->oauth->businessIdForHub($ev['portalId']);
                if (! $businessId) {
                    Log::warning('[HubSpot webhook] no connection for portal', ['portal_id' => $ev['portalId']]);

                    continue;
                }
                $type = strtolower((string) ($ev['subscriptionType'] ?? ''));
                $hubspotId = (string) $ev['objectId'];
                Tenant::run($businessId, fn () => str_contains($type, 'deletion')
                    ? $this->sync->deleteFromHubspot($hubspotId)
                    : $this->sync->pullContact($hubspotId));
            } catch (\Throwable $e) {
                Log::error('[HubSpot webhook] event failed', ['event' => $ev, 'error' => $e->getMessage()]);
            }
        }
    }
}
