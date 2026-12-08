<?php

namespace App\Services\Connectors;

use App\Models\HubspotConnection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** HubSpot OAuth: consent URL, code exchange, status, disconnect, auto-refreshing access token. */
class HubspotService
{
    public const SCOPES = ['oauth', 'crm.objects.contacts.read', 'crm.objects.contacts.write', 'automation'];

    public const STATE_PURPOSE = 'hubspot';

    public const AUTHORIZE_URL = 'https://app.hubspot.com/oauth/authorize';

    public const TOKEN_URL = 'https://api.hubapi.com/oauth/v1/token';

    public const TOKEN_INFO_URL = 'https://api.hubapi.com/oauth/v1/access-tokens';

    public const REFRESH_TOKENS_URL = 'https://api.hubapi.com/oauth/v1/refresh-tokens';

    public const CONTACTS_URL = 'https://api.hubapi.com/crm/v3/objects/contacts';

    public const TIMELINE_EVENTS_URL = 'https://api.hubapi.com/integrators/timeline/v4/events';

    public static function isConfigured(): bool
    {
        return (bool) (config('services.hubspot.client_id') && config('services.hubspot.client_secret'));
    }

    public static function redirectUri(): string
    {
        return (string) (config('services.hubspot.redirect_uri') ?: url('/api/v1/connectors/hubspot/callback'));
    }

    public function buildAuthUrl(string $businessId): string
    {
        if (! self::isConfigured()) {
            throw new ConnectorException('HubSpot is not configured on the server.', 501);
        }

        return self::AUTHORIZE_URL.'?'.http_build_query([
            'client_id' => config('services.hubspot.client_id'),
            'redirect_uri' => self::redirectUri(),
            'scope' => implode(' ', self::SCOPES),
            'state' => OAuthState::make($businessId, self::STATE_PURPOSE),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    private function requestToken(array $body): array
    {
        $res = Http::asForm()->timeout(15)->post(self::TOKEN_URL, $body);
        $json = $res->json() ?? [];
        if (! $res->successful() || empty($json['access_token'])) {
            throw new ConnectorException('HubSpot token request failed ('.$res->status().'): '.($json['message'] ?? 'unknown error'));
        }

        return $json;
    }

    private function tokenInfo(string $accessToken): array
    {
        try {
            $res = Http::timeout(10)->get(self::TOKEN_INFO_URL.'/'.$accessToken);

            return $res->successful() ? ($res->json() ?? []) : [];
        } catch (\Throwable $e) {
            Log::warning('[HubSpot] Could not fetch token info', ['error' => $e->getMessage()]);

            return [];
        }
    }

    /** Exchanges the code and persists the connection. Returns the business id. */
    public function handleCallback(string $code, string $state): string
    {
        $businessId = OAuthState::verify($state, self::STATE_PURPOSE);
        if (! $businessId) {
            throw new ConnectorException('Invalid or expired authorization state.');
        }
        if (! self::isConfigured()) {
            throw new ConnectorException('HubSpot is not configured on the server.', 501);
        }

        $tokens = $this->requestToken([
            'grant_type' => 'authorization_code',
            'client_id' => config('services.hubspot.client_id'),
            'client_secret' => config('services.hubspot.client_secret'),
            'redirect_uri' => self::redirectUri(),
            'code' => $code,
        ]);
        $info = $this->tokenInfo($tokens['access_token']);

        $conn = HubspotConnection::withoutGlobalScope('business')->firstOrNew(['business_id' => $businessId]);
        $conn->business_id = $businessId;
        $conn->fill([
            'hub_id' => isset($info['hub_id']) ? (string) $info['hub_id'] : null,
            'hub_domain' => $info['hub_domain'] ?? null,
            'account_email' => $info['user'] ?? null,
            'access_token_encrypted' => $tokens['access_token'],
            'refresh_token_encrypted' => $tokens['refresh_token'] ?? null,
            'expiry_date' => now()->addSeconds((int) ($tokens['expires_in'] ?? 1800)),
            'scope' => isset($info['scopes']) ? implode(' ', (array) $info['scopes']) : implode(' ', self::SCOPES),
        ])->save();

        return $businessId;
    }

    public function status(string $businessId): array
    {
        $conn = HubspotConnection::withoutGlobalScope('business')->where('business_id', $businessId)->first();
        if (! $conn) {
            return ['connected' => false, 'configured' => self::isConfigured()];
        }

        return [
            'connected' => true,
            'configured' => self::isConfigured(),
            'email' => $conn->account_email,
            'hub_id' => $conn->hub_id,
            'hub_domain' => $conn->hub_domain,
            'scope' => $conn->scope,
            'connected_at' => $conn->created_at,
        ];
    }

    public function disconnect(string $businessId): void
    {
        $conn = HubspotConnection::withoutGlobalScope('business')->where('business_id', $businessId)->first();
        if (! $conn) {
            return;
        }
        if ($refresh = $conn->refresh_token_encrypted) {
            try {
                Http::timeout(10)->delete(self::REFRESH_TOKENS_URL.'/'.$refresh);
            } catch (\Throwable $e) {
                Log::warning('[HubSpot] Refresh-token revoke failed (continuing to delete)', ['error' => $e->getMessage()]);
            }
        }
        $conn->delete();
    }

    public function isConnected(string $businessId): bool
    {
        return HubspotConnection::withoutGlobalScope('business')->where('business_id', $businessId)->exists();
    }

    /** A valid access token (refreshed + persisted when within 60s of expiry). */
    public function accessToken(string $businessId): string
    {
        $conn = HubspotConnection::withoutGlobalScope('business')->where('business_id', $businessId)->first();
        if (! $conn) {
            throw new ConnectorException('HubSpot account is not connected.');
        }
        $current = $conn->access_token_encrypted;
        if ($current && $conn->expiry_date && $conn->expiry_date->getTimestamp() - time() > 60) {
            return $current;
        }
        $refresh = $conn->refresh_token_encrypted;
        if (! $refresh) {
            throw new ConnectorException('HubSpot account is not connected.');
        }
        $tokens = $this->requestToken([
            'grant_type' => 'refresh_token',
            'client_id' => config('services.hubspot.client_id'),
            'client_secret' => config('services.hubspot.client_secret'),
            'refresh_token' => $refresh,
        ]);
        $conn->forceFill([
            'access_token_encrypted' => $tokens['access_token'],
            'refresh_token_encrypted' => $tokens['refresh_token'] ?? $refresh,
            'expiry_date' => now()->addSeconds((int) ($tokens['expires_in'] ?? 1800)),
        ])->save();

        return $tokens['access_token'];
    }

    /** Most-recent connection for a HubSpot portal id wins. */
    public function businessIdForHub(string|int $hubId): ?string
    {
        return HubspotConnection::withoutGlobalScope('business')
            ->where('hub_id', (string) $hubId)->orderByDesc('created_at')->value('business_id');
    }
}
