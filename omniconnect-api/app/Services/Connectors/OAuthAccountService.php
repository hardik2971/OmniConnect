<?php

namespace App\Services\Connectors;

use App\Models\ConnectedAccount;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Signing in to an outside account and keeping the sign-in alive. The provider sends the person back to our own web app,
 * which finishes the sign-in as that person, so a link made by someone else can't attach an account to a stranger's workspace.
 */
class OAuthAccountService
{
    public const META = 'meta';

    public const GOOGLE_CALENDAR = 'google_calendar';

    public const SALESFORCE = 'salesforce';

    public const ZOHO = 'zoho';

    public const PROVIDERS = [
        self::META => ['label' => 'Facebook', 'config' => 'services.meta', 'id' => 'app_id', 'secret' => 'app_secret', 'scopes' => [
            'pages_show_list', 'pages_messaging', 'pages_manage_metadata', 'pages_read_engagement', 'pages_manage_posts', 'pages_manage_ads', 'business_management',
            'instagram_basic', 'instagram_manage_messages', 'instagram_content_publish', 'ads_read', 'ads_management',
            // Comment to DM: read and answer comments, like them on Facebook.
            'pages_read_user_content', 'pages_manage_engagement', 'instagram_manage_comments',
            // Lead ads: read the leads people leave in Instant Forms.
            'leads_retrieval',
        ]],
        self::GOOGLE_CALENDAR => ['label' => 'Google Calendar', 'config' => 'services.google', 'id' => 'client_id', 'secret' => 'client_secret', 'scopes' => [
            'https://www.googleapis.com/auth/calendar.events', 'https://www.googleapis.com/auth/calendar.freebusy', 'https://www.googleapis.com/auth/userinfo.email',
        ]],
        self::SALESFORCE => ['label' => 'Salesforce', 'config' => 'services.salesforce', 'id' => 'client_id', 'secret' => 'client_secret', 'scopes' => ['api', 'refresh_token']],
        self::ZOHO => ['label' => 'Zoho CRM', 'config' => 'services.zoho', 'id' => 'client_id', 'secret' => 'client_secret', 'scopes' => ['ZohoCRM.modules.contacts.ALL', 'ZohoCRM.org.READ', 'ZohoSearch.securesearch.READ', 'ZohoCRM.settings.fields.READ']],
    ];

    public function isConfigured(string $provider): bool
    {
        $p = self::PROVIDERS[$provider];

        return (bool) (config($p['config'].'.'.$p['id']) && config($p['config'].'.'.$p['secret']));
    }

    public static function redirectUri(string $provider): string
    {
        return rtrim((string) config('services.frontend_url'), '/').'/connect/'.str_replace('_', '-', $provider);
    }

    public function authUrl(string $provider, User $user): string
    {
        $p = self::PROVIDERS[$provider];
        $this->assertConfigured($provider);
        $state = OAuthState::make(Tenant::idOrFail(), $this->purpose($provider, $user), 900);
        $query = [
            'client_id' => config($p['config'].'.'.$p['id']), 'redirect_uri' => self::redirectUri($provider),
            'response_type' => 'code', 'state' => $state, 'scope' => implode(in_array($provider, [self::META, self::ZOHO], true) ? ',' : ' ', $p['scopes']),
        ];
        [$url, $extra] = match ($provider) {
            self::META => ['https://www.facebook.com/'.config('services.meta.graph_version').'/dialog/oauth', ['auth_type' => 'rerequest']],
            self::GOOGLE_CALENDAR => ['https://accounts.google.com/o/oauth2/v2/auth', ['access_type' => 'offline', 'prompt' => 'consent']],
            self::SALESFORCE => [$this->salesforceUrl().'/services/oauth2/authorize', [
                'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $this->verifier($state), true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256', 'prompt' => 'login consent',
            ]],
            self::ZOHO => [rtrim((string) config('services.zoho.accounts_url'), '/').'/oauth/v2/auth', ['access_type' => 'offline', 'prompt' => 'consent']],
        };

        return $url.'?'.http_build_query($query + $extra, '', '&', PHP_QUERY_RFC3986);
    }

    /** @param  ?string  $server  Zoho names the server of the person's region in its answer */
    public function finish(string $provider, User $user, string $code, string $state, ?string $server = null): ConnectedAccount
    {
        $this->assertConfigured($provider);
        if (OAuthState::verify($state, $this->purpose($provider, $user)) !== Tenant::idOrFail()) {
            throw new ConnectorException('This sign-in has expired or belongs to another workspace. Start again.', 422);
        }
        $p = self::PROVIDERS[$provider];
        $fields = ['client_id' => config($p['config'].'.'.$p['id']), 'client_secret' => config($p['config'].'.'.$p['secret']), 'redirect_uri' => self::redirectUri($provider), 'code' => $code];
        $values = match ($provider) {
            self::META => $this->finishMeta($fields),
            self::GOOGLE_CALENDAR => $this->finishGoogle($fields),
            self::SALESFORCE => $this->finishSalesforce($fields, $state),
            self::ZOHO => $this->finishZoho($fields, $server),
        };
        $account = ConnectedAccount::firstOrNew(['provider' => $provider]);
        if ($account->exists && $account->external_id !== $values['external_id']) {
            $account->settings = null; // choices made for another account
        }
        if (isset($values['settings'])) {
            $values['settings'] += $account->settings ?? [];
        }
        $account->fill($values + ['last_error' => null, 'created_by' => $user->id])->save();

        return $account;
    }

    public function account(string $provider): ?ConnectedAccount
    {
        return ConnectedAccount::where('provider', $provider)->first();
    }

    public function accountOrFail(string $provider): ConnectedAccount
    {
        return $this->account($provider) ?? throw new ConnectorException(self::PROVIDERS[$provider]['label'].' is not connected.', 409);
    }

    public function disconnect(string $provider): void
    {
        if (! $account = $this->account($provider)) {
            return;
        }
        // Meta's sign-in is shared with Pages that stay connected, so it is only forgotten here.
        rescue(fn () => match ($provider) {
            self::SALESFORCE => Http::asForm()->timeout(10)->post($account->base_url.'/services/oauth2/revoke', ['token' => $account->refresh_token_encrypted ?: $account->access_token_encrypted]),
            default => null,
        }, report: false);
        $account->delete();
        if ($provider === self::GOOGLE_CALENDAR) {
            GoogleAccess::release($account->external_id, $account->refresh_token_encrypted ?: $account->access_token_encrypted);
        }
    }

    /** A working access token, renewed when it is about to end. */
    public function token(ConnectedAccount $a, bool $force = false): string
    {
        $fresh = fn (ConnectedAccount $x) => ! $x->expires_at || $x->expires_at->gt(now()->addMinute());
        if (! $force && $fresh($a)) {
            return $a->access_token_encrypted;
        }
        if (! $a->refresh_token_encrypted) {
            throw new ConnectorException('The sign-in to '.self::PROVIDERS[$a->provider]['label'].' has ended. Connect it again.', 409);
        }
        $old = $a->access_token_encrypted;

        return Cache::lock('connected-account:'.$a->id, 30)->block(20, function () use ($a, $old, $fresh) {
            $a->refresh();
            if ($a->access_token_encrypted !== $old && $fresh($a)) {
                return $a->access_token_encrypted; // renewed by another request meanwhile
            }
            $p = self::PROVIDERS[$a->provider];
            $url = match ($a->provider) {
                self::GOOGLE_CALENDAR => 'https://oauth2.googleapis.com/token',
                self::SALESFORCE => $this->salesforceUrl().'/services/oauth2/token',
                self::ZOHO => ($a->settings['accounts_url'] ?? rtrim((string) config('services.zoho.accounts_url'), '/')).'/oauth/v2/token',
            };
            $data = $this->exchange($a->provider, $url, [
                'grant_type' => 'refresh_token', 'refresh_token' => $a->refresh_token_encrypted,
                'client_id' => config($p['config'].'.'.$p['id']), 'client_secret' => config($p['config'].'.'.$p['secret']),
            ]);
            $a->update(array_filter(['access_token_encrypted' => $data['access_token'], 'refresh_token_encrypted' => $data['refresh_token'] ?? null,
                'expires_at' => isset($data['expires_in']) ? now()->addSeconds((int) $data['expires_in']) : null]));

            return $data['access_token'];
        });
    }

    /** A signed request; tried once more with a new token when the account says the old one ended. */
    public function request(ConnectedAccount $a, string $method, string $url, array $options = []): Response
    {
        $send = fn (string $token) => Http::withHeaders(['Authorization' => ($a->provider === self::ZOHO ? 'Zoho-oauthtoken ' : 'Bearer ').$token])
            ->acceptJson()->timeout(25)->send($method, $url, $options);
        try {
            $res = $send($this->token($a));
            if ($res->status() === 401 && $a->refresh_token_encrypted) {
                $res = $send($this->token($a, true));
            }
        } catch (ConnectionException) {
            throw new ConnectorException(self::PROVIDERS[$a->provider]['label'].' could not be reached. Try again in a moment.', 502);
        }

        return $res;
    }

    // ── internals ────────────────────────────────────────────────────────────

    private function finishMeta(array $fields): array
    {
        $graph = config('services.meta.graph_url').'/'.config('services.meta.graph_version');
        $short = $this->exchange(self::META, $graph.'/oauth/access_token', $fields);
        // The first token lasts an hour or two; this one about 60 days.
        $long = $this->exchange(self::META, $graph.'/oauth/access_token', ['grant_type' => 'fb_exchange_token', 'fb_exchange_token' => $short['access_token'],
            'client_id' => $fields['client_id'], 'client_secret' => $fields['client_secret']]);
        $me = Http::withToken($long['access_token'])->timeout(15)->get($graph.'/me', ['fields' => 'id,name'])->json() ?? [];

        return ['external_id' => $me['id'] ?? null, 'name' => $me['name'] ?? null, 'access_token_encrypted' => $long['access_token'], 'refresh_token_encrypted' => null,
            'expires_at' => isset($long['expires_in']) ? now()->addSeconds((int) $long['expires_in']) : null];
    }

    private function finishGoogle(array $fields): array
    {
        $t = $this->exchange(self::GOOGLE_CALENDAR, 'https://oauth2.googleapis.com/token', $fields + ['grant_type' => 'authorization_code']);
        if (empty($t['refresh_token'])) {
            throw new ConnectorException('Google did not give lasting access. Try again and allow every permission.', 422);
        }
        if (! str_contains((string) ($t['scope'] ?? ''), 'calendar.events')) {
            throw new ConnectorException('The calendar permission was not ticked. Connect again and allow it.', 422);
        }
        $email = Http::withToken($t['access_token'])->timeout(10)->get('https://www.googleapis.com/oauth2/v2/userinfo')->json('email');

        return ['external_id' => $email, 'name' => $email, 'access_token_encrypted' => $t['access_token'], 'refresh_token_encrypted' => $t['refresh_token'],
            'expires_at' => now()->addSeconds((int) ($t['expires_in'] ?? 3600))];
    }

    private function finishSalesforce(array $fields, string $state): array
    {
        $t = $this->exchange(self::SALESFORCE, $this->salesforceUrl().'/services/oauth2/token', $fields + ['grant_type' => 'authorization_code', 'code_verifier' => $this->verifier($state)]);
        $base = rtrim((string) ($t['instance_url'] ?? ''), '/');
        if (! preg_match('#^https://[a-z0-9.-]+\.(salesforce|force)\.com$#i', $base)) {
            throw new ConnectorException('Salesforce gave an unexpected address.', 422);
        }
        $me = Http::withToken($t['access_token'])->timeout(15)->get($base.'/services/oauth2/userinfo')->json() ?? [];

        return ['external_id' => $me['organization_id'] ?? $base, 'name' => $me['email'] ?? $me['preferred_username'] ?? $base, 'base_url' => $base,
            'access_token_encrypted' => $t['access_token'], 'refresh_token_encrypted' => $t['refresh_token'] ?? null, 'expires_at' => null];
    }

    private function finishZoho(array $fields, ?string $server): array
    {
        $server = rtrim($server ?: (string) config('services.zoho.accounts_url'), '/');
        if (! preg_match('#^https://accounts\.zoho(cloud)?\.(com|eu|in|com\.au|com\.cn|jp|sa|ca|uk|ae)$#', $server)) {
            throw new ConnectorException('Zoho gave an unexpected address.', 422);
        }
        $t = $this->exchange(self::ZOHO, $server.'/oauth/v2/token', $fields + ['grant_type' => 'authorization_code']);
        $base = rtrim((string) ($t['api_domain'] ?? ''), '/');
        if (! preg_match('#^https://www\.zohoapis\.(com|eu|in|com\.au|com\.cn|jp|sa|ca|uk|ae)$#', $base)) {
            throw new ConnectorException('Zoho gave an unexpected address.', 422);
        }
        $org = Http::withHeaders(['Authorization' => 'Zoho-oauthtoken '.$t['access_token']])->timeout(15)->get($base.'/crm/v6/org')->json('org.0') ?? [];

        return ['external_id' => (string) ($org['id'] ?? $base), 'name' => $org['company_name'] ?? 'Zoho CRM', 'base_url' => $base, 'settings' => ['accounts_url' => $server],
            'access_token_encrypted' => $t['access_token'], 'refresh_token_encrypted' => $t['refresh_token'] ?? null, 'expires_at' => now()->addSeconds((int) ($t['expires_in'] ?? 3600))];
    }

    /** Zoho answers 200 with an "error" field, so the token itself is what counts. */
    private function exchange(string $provider, string $url, array $fields): array
    {
        try {
            $res = Http::asForm()->acceptJson()->timeout(20)->post($url, $fields);
        } catch (ConnectionException) {
            throw new ConnectorException(self::PROVIDERS[$provider]['label'].' could not be reached. Try again in a moment.', 502);
        }
        $data = $res->json();
        if (! $res->successful() || empty($data['access_token'])) {
            $reason = $data['error_description'] ?? $data['error']['message'] ?? $data['error'] ?? 'no reason given';
            throw new ConnectorException(self::PROVIDERS[$provider]['label'].' did not accept the sign-in: '.(is_string($reason) ? $reason : 'no reason given').'. Connect it again.', 422);
        }

        return $data;
    }

    private function assertConfigured(string $provider): void
    {
        if (! $this->isConfigured($provider)) {
            throw new ConnectorException(self::PROVIDERS[$provider]['label'].' is not set up on the server yet.', 501);
        }
    }

    private function purpose(string $provider, User $user): string
    {
        return 'oauth:'.$provider.':'.$user->id;
    }

    /** PKCE secret, worked out from the state instead of being stored. */
    private function verifier(string $state): string
    {
        return hash_hmac('sha256', $state, (string) config('app.key'));
    }

    private function salesforceUrl(): string
    {
        return rtrim((string) config('services.salesforce.login_url'), '/');
    }
}
