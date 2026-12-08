<?php

namespace App\Services\WhatsApp;

use App\Exceptions\ServiceUnavailableException;
use App\Exceptions\WhatsAppException;
use App\Models\Business;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * WhatsApp Business Account connection for a business: embedded signup (code exchange), manual connect,
 * channel status, business profile (+ picture via resumable upload), catalog linking and disconnect.
 */
class WabaService
{
    public const VERTICALS = ['UNDEFINED', 'OTHER', 'AUTO', 'BEAUTY', 'APPAREL', 'EDU', 'ENTERTAIN', 'EVENT_PLAN', 'FINANCE', 'GROCERY',
        'GOVT', 'HOTEL', 'HEALTH', 'NONPROFIT', 'PROF_SERVICES', 'RETAIL', 'TRAVEL', 'RESTAURANT', 'NOT_A_BIZ'];

    private const PHONE_FIELDS = 'id,display_phone_number,verified_name,quality_rating,messaging_limit_tier,name_status,code_verification_status,status,platform_type,throughput,is_official_business_account';

    public function __construct(
        private WhatsAppCloudService $cloud,
        private TemplateService $templates,
    ) {}

    public function format(Business $b): ?array
    {
        if (! $b->phone_number_id && ! $b->waba_id) {
            return null;
        }

        return [
            'id' => $b->id,
            'waba_id' => $b->waba_id,
            'phone_number_id' => $b->phone_number_id,
            'display_phone_number' => $b->phone_number,
            'verified_name' => $b->display_name,
            'quality_rating' => $b->quality_rating,
            'messaging_limit_tier' => $b->messaging_limit_tier,
            'about' => $b->about,
            'address' => $b->business_address,
            'description' => $b->description,
            'email' => $b->email,
            'websites' => $b->websites ?? [],
            'vertical' => $b->industry,
            'profile_picture_url' => $b->logo_url,
            'status' => $b->channel_status,
            'is_coexistence' => (bool) $b->is_coexistence,
            'catalog_id' => $b->catalog_id,
            'catalog_name' => $b->catalog_name,
            'calling_enabled' => (bool) $b->calling_enabled,
            'connected_at' => $b->connected_at?->toIso8601String(),
            'profile_synced_at' => $b->profile_synced_at?->toIso8601String(),
            'profile_sync_error' => $b->profile_sync_error,
            'logo_synced_at' => $b->logo_synced_at?->toIso8601String(),
        ];
    }

    // ── Connect ──────────────────────────────────────────────────────────────

    /** Embedded signup: exchanges the FB Login code for a business token and wires up the WABA + number. */
    public function embeddedSignup(Business $b, string $code, ?string $wabaId, ?string $phoneNumberId, ?string $pin): Business
    {
        $appId = (string) config('services.meta.app_id');
        $secret = (string) config('services.meta.app_secret');
        if ($appId === '' || $secret === '') {
            throw new ServiceUnavailableException('Embedded signup is not configured (META_APP_ID / META_APP_SECRET).');
        }

        $token = $this->exchangeCode($appId, $secret, $code);

        if (! $wabaId || ! $phoneNumberId) {
            [$wabaId, $phoneNumberId] = $this->discoverAssets($appId, $secret, $token, $wabaId, $phoneNumberId);
        }
        if (! $wabaId || ! $phoneNumberId) {
            throw ValidationException::withMessages(['code' => 'Could not determine the WhatsApp Business Account / phone number from the signup. Please retry the signup.']);
        }

        return $this->attach($b, $wabaId, $phoneNumberId, $token, $pin, true);
    }

    /** Manual connect with a system-user token. */
    public function connectManual(Business $b, string $wabaId, string $phoneNumberId, string $token): Business
    {
        return $this->attach($b, $wabaId, $phoneNumberId, $token, null, false);
    }

    private function attach(Business $b, string $wabaId, string $phoneNumberId, string $token, ?string $pin, bool $register): Business
    {
        $taken = Business::where('phone_number_id', $phoneNumberId)->where('id', '!=', $b->id)->whereIn('channel_status', ['connected', 'restricted'])->exists();
        if ($taken) {
            throw ValidationException::withMessages(['phone_number_id' => 'This WhatsApp number is already connected to another account.']);
        }

        $phone = $this->cloud->graphWithToken($token, 'GET', $phoneNumberId, ['fields' => self::PHONE_FIELDS], 'The access token cannot read this phone number.');

        // Subscribe our app to the WABA's webhooks.
        $this->cloud->graphWithToken($token, 'POST', $wabaId.'/subscribed_apps', [], 'Could not subscribe the app to the WhatsApp Business Account.');

        $coexistence = strtoupper((string) ($phone['platform_type'] ?? '')) === 'CLOUD_API' ? false : ! empty($phone['is_on_biz_app']);
        if ($register && ! $coexistence && strtoupper((string) ($phone['status'] ?? '')) !== 'CONNECTED') {
            try {
                $this->cloud->graphWithToken($token, 'POST', $phoneNumberId.'/register', [
                    'messaging_product' => 'whatsapp',
                    'pin' => $pin ?: (string) random_int(100000, 999999),
                ], 'Could not register the phone number with the Cloud API.');
            } catch (WhatsAppException $e) {
                Log::warning('Phone register failed during signup', ['business' => $b->id, 'error' => $e->getMessage()]);
            }
        }

        $b->update([
            'waba_id' => $wabaId,
            'phone_number_id' => $phoneNumberId,
            'access_token' => $token,
            'phone_number' => preg_replace('/\D/', '', (string) ($phone['display_phone_number'] ?? '')) ?: null,
            'display_name' => $phone['verified_name'] ?? null,
            'quality_rating' => $phone['quality_rating'] ?? null,
            'messaging_limit_tier' => $phone['messaging_limit_tier'] ?? null,
            'channel_status' => 'connected',
            'connected_at' => now(),
            'disconnected_at' => null,
            'is_coexistence' => $coexistence,
        ]);

        try {
            $this->syncProfile($b);
        } catch (\Throwable $e) {
            Log::info('Profile sync after connect failed', ['error' => $e->getMessage()]);
        }
        try {
            $this->templates->sync($b);
        } catch (\Throwable $e) {
            Log::info('Template sync after connect failed', ['error' => $e->getMessage()]);
        }

        return $b->fresh();
    }

    private function exchangeCode(string $appId, string $secret, string $code): string
    {
        $url = $this->cloud->baseUrl().'/oauth/access_token';
        $attempts = [['client_id' => $appId, 'client_secret' => $secret, 'code' => $code]];
        // #36008 = redirect_uri mismatch: the JS SDK flow sometimes needs an explicit empty redirect_uri.
        $attempts[] = $attempts[0] + ['redirect_uri' => ''];
        $last = null;
        foreach ($attempts as $params) {
            $res = Http::acceptJson()->timeout(30)->get($url, $params);
            $data = $res->json() ?? [];
            if ($res->successful() && ! empty($data['access_token'])) {
                return (string) $data['access_token'];
            }
            $last = WhatsAppException::fromResponse($data, $res->status(), 'Meta rejected the signup code. Please retry the signup.');
            if (($data['error']['code'] ?? null) !== 36008) {
                break;
            }
        }
        throw $last;
    }

    /** @return array{0: ?string, 1: ?string} */
    private function discoverAssets(string $appId, string $secret, string $token, ?string $wabaId, ?string $phoneNumberId): array
    {
        if (! $wabaId) {
            $debug = $this->cloud->graphWithToken($appId.'|'.$secret, 'GET', 'debug_token', ['input_token' => $token]);
            foreach ($debug['data']['granular_scopes'] ?? [] as $scope) {
                if (in_array($scope['scope'] ?? '', ['whatsapp_business_management', 'whatsapp_business_messaging'], true) && ! empty($scope['target_ids'])) {
                    $wabaId = (string) $scope['target_ids'][0];
                    break;
                }
            }
        }
        if ($wabaId && ! $phoneNumberId) {
            $numbers = $this->cloud->graphWithToken($token, 'GET', $wabaId.'/phone_numbers', ['fields' => 'id,display_phone_number']);
            $phoneNumberId = isset($numbers['data'][0]['id']) ? (string) $numbers['data'][0]['id'] : null;
        }

        return [$wabaId, $phoneNumberId];
    }

    public function disconnect(Business $b): Business
    {
        if ($b->waba_id && $b->access_token) {
            try {
                $this->cloud->graph($b, 'DELETE', $b->waba_id.'/subscribed_apps');
            } catch (\Throwable $e) {
                Log::info('Unsubscribe on disconnect failed', ['error' => $e->getMessage()]);
            }
        }
        $b->update([
            'access_token' => null,
            'phone_number_id' => null,
            'waba_id' => null,
            'channel_status' => 'not_connected',
            'disconnected_at' => now(),
            'catalog_id' => null,
            'catalog_name' => null,
            'catalog_connected_at' => null,
            'calling_enabled' => false,
        ]);

        return $b->fresh();
    }

    // ── Status ───────────────────────────────────────────────────────────────

    public function channelStatus(Business $b, bool $refresh = true): array
    {
        $issues = [];
        if ($refresh && $b->phone_number_id && $b->access_token) {
            try {
                $phone = $this->cloud->graph($b, 'GET', $b->phone_number_id, ['fields' => self::PHONE_FIELDS]);
                $metaStatus = strtoupper((string) ($phone['status'] ?? ''));
                $b->update(array_filter([
                    'quality_rating' => $phone['quality_rating'] ?? null,
                    'messaging_limit_tier' => $phone['messaging_limit_tier'] ?? null,
                    'display_name' => $phone['verified_name'] ?? null,
                    'channel_status' => match ($metaStatus) {
                        'CONNECTED' => 'connected',
                        'FLAGGED', 'RESTRICTED', 'RATE_LIMITED' => 'restricted',
                        'BANNED', 'DELETED', 'DISCONNECTED' => 'disconnected',
                        'PENDING', 'UNVERIFIED' => 'pending',
                        default => null,
                    },
                ]));
                if (($phone['name_status'] ?? null) && ! in_array($phone['name_status'], ['APPROVED', 'AVAILABLE_WITHOUT_REVIEW'], true)) {
                    $issues[] = 'Display name status: '.strtolower((string) $phone['name_status']);
                }
                if (($phone['code_verification_status'] ?? null) === 'NOT_VERIFIED') {
                    $issues[] = 'Phone number is not verified.';
                }
            } catch (WhatsAppException $e) {
                $issues[] = $e->getMessage();
                if (in_array($e->metaCode, [190, 200, 10], true)) {
                    $b->update(['channel_status' => 'disconnected']);
                    $issues[] = 'The access token is no longer valid. Reconnect WhatsApp.';
                }
            }
        }
        if (($b->quality_rating ?? null) === 'RED') {
            $issues[] = 'Quality rating is low; messaging may be limited.';
        }

        return [
            'connected' => $b->isChannelConnected(),
            'status' => $b->channel_status,
            'phone_number' => $b->phone_number ? '+'.$b->phone_number : null,
            'display_name' => $b->display_name,
            'quality_rating' => $b->quality_rating,
            'messaging_limit' => $b->messaging_limit_tier,
            'is_coexistence' => (bool) $b->is_coexistence,
            'issues' => array_values(array_unique($issues)),
        ];
    }

    // ── Profile ──────────────────────────────────────────────────────────────

    public function syncProfile(Business $b): Business
    {
        try {
            $res = $this->cloud->graph($b, 'GET', $this->cloud->phoneNumberId($b).'/whatsapp_business_profile', [
                'fields' => 'about,address,description,email,profile_picture_url,websites,vertical',
            ]);
        } catch (WhatsAppException $e) {
            $b->update(['profile_sync_error' => mb_substr($e->getMessage(), 0, 255)]);
            throw $e;
        }
        $p = $res['data'][0] ?? [];
        $b->update([
            'about' => isset($p['about']) ? mb_substr($p['about'], 0, 139) : $b->about,
            'business_address' => isset($p['address']) ? mb_substr($p['address'], 0, 256) : $b->business_address,
            'description' => isset($p['description']) ? mb_substr($p['description'], 0, 512) : $b->description,
            'email' => $p['email'] ?? $b->email,
            'websites' => $p['websites'] ?? $b->websites,
            'industry' => $p['vertical'] ?? $b->industry,
            'profile_synced_at' => now(),
            'profile_sync_error' => null,
        ]);
        if (! empty($p['profile_picture_url'])) {
            $this->storeLogoFromUrl($b, $p['profile_picture_url']);
        }

        return $b->fresh();
    }

    /** Updates the WhatsApp business profile (Meta first, then local). */
    public function updateProfile(Business $b, array $data): Business
    {
        $map = ['about' => 'about', 'address' => 'business_address', 'description' => 'description', 'email' => 'email', 'websites' => 'websites', 'vertical' => 'industry'];
        $meta = array_intersect_key($data, $map);
        if (isset($meta['vertical']) && ! in_array($meta['vertical'], self::VERTICALS, true)) {
            throw ValidationException::withMessages(['vertical' => 'Unknown business category.']);
        }
        if ($meta && $b->phone_number_id && $b->access_token) {
            $this->cloud->graph($b, 'POST', $b->phone_number_id.'/whatsapp_business_profile', ['messaging_product' => 'whatsapp'] + $meta);
        }
        $local = [];
        foreach ($meta as $k => $v) {
            $local[$map[$k]] = $v;
        }
        if ($local) {
            $local['profile_synced_at'] = $b->phone_number_id && $b->access_token ? now() : $b->profile_synced_at;
            $b->update($local);
        }

        return $b->fresh();
    }

    public function uploadProfilePicture(Business $b, UploadedFile $file): Business
    {
        $bytes = (string) file_get_contents($file->getRealPath());
        $mime = (string) ($file->getMimeType() ?: 'image/jpeg');
        if ($b->phone_number_id && $b->access_token) {
            $handle = $this->templates->resumableUpload($b, $bytes, $mime);
            $this->cloud->graph($b, 'POST', $b->phone_number_id.'/whatsapp_business_profile', [
                'messaging_product' => 'whatsapp', 'profile_picture_handle' => $handle,
            ]);
        }
        $this->storeLogo($b, $bytes, $file->getClientOriginalExtension() ?: 'jpg');

        return $b->fresh();
    }

    public function syncProfilePicture(Business $b): Business
    {
        $res = $this->cloud->graph($b, 'GET', $this->cloud->phoneNumberId($b).'/whatsapp_business_profile', ['fields' => 'profile_picture_url']);
        $url = $res['data'][0]['profile_picture_url'] ?? null;
        if (! $url) {
            $b->update(['logo_sync_error' => 'No profile picture is set on WhatsApp.']);

            return $b->fresh();
        }
        $this->storeLogoFromUrl($b, $url);

        return $b->fresh();
    }

    public function removeProfilePicture(Business $b): Business
    {
        $this->deleteStoredLogo($b);
        $b->update(['logo_url' => null, 'logo_synced_at' => null]);

        return $b->fresh();
    }

    // ── Catalog ──────────────────────────────────────────────────────────────

    public function catalog(Business $b): array
    {
        $available = [];
        $error = null;
        if ($b->waba_id && $b->access_token) {
            try {
                $res = $this->cloud->graph($b, 'GET', $b->waba_id.'/product_catalogs', ['fields' => 'id,name,product_count,vertical']);
                $available = $res['data'] ?? [];
            } catch (WhatsAppException $e) {
                $error = $e->getMessage();
            }
        }

        return [
            'connected' => (bool) $b->catalog_id,
            'catalog_id' => $b->catalog_id,
            'catalog_name' => $b->catalog_name,
            'connected_at' => $b->catalog_connected_at?->toIso8601String(),
            'available' => $available,
            'error' => $error,
        ];
    }

    public function connectCatalog(Business $b, string $catalogId): array
    {
        if (! $b->waba_id) {
            throw WhatsAppException::notConnected();
        }
        $info = $this->cloud->graph($b, 'GET', $catalogId, ['fields' => 'id,name']);
        $this->cloud->graph($b, 'POST', $b->waba_id.'/product_catalogs', ['catalog_id' => $catalogId]);
        try {
            $this->cloud->graph($b, 'POST', $this->cloud->phoneNumberId($b).'/whatsapp_commerce_settings?'.http_build_query(['is_catalog_visible' => 'true', 'is_cart_enabled' => 'true']));
        } catch (WhatsAppException $e) {
            Log::info('Commerce settings update failed', ['error' => $e->getMessage()]);
        }
        $b->update(['catalog_id' => $catalogId, 'catalog_name' => $info['name'] ?? null, 'catalog_connected_at' => now()]);

        return $this->catalog($b->fresh());
    }

    public function disconnectCatalog(Business $b): array
    {
        if ($b->catalog_id && $b->waba_id && $b->access_token) {
            try {
                $this->cloud->graph($b, 'DELETE', $b->waba_id.'/product_catalogs?'.http_build_query(['catalog_id' => $b->catalog_id]));
            } catch (WhatsAppException $e) {
                Log::info('Catalog unlink failed', ['error' => $e->getMessage()]);
            }
        }
        $b->update(['catalog_id' => null, 'catalog_name' => null, 'catalog_connected_at' => null]);

        return $this->catalog($b->fresh());
    }

    public function catalogProducts(Business $b, ?string $after, int $limit): array
    {
        $catalogId = $this->requireCatalog($b);
        $res = $this->cloud->graph($b, 'GET', $catalogId.'/products', array_filter([
            'fields' => 'id,name,retailer_id,description,price,currency,image_url,availability,url',
            'limit' => $limit,
            'after' => $after,
        ]));

        return ['data' => $res['data'] ?? [], 'next_cursor' => isset($res['paging']['next']) ? ($res['paging']['cursors']['after'] ?? null) : null];
    }

    public function catalogSets(Business $b): array
    {
        $catalogId = $this->requireCatalog($b);

        return $this->cloud->graph($b, 'GET', $catalogId.'/product_sets', ['fields' => 'id,name,filter,product_count'])['data'] ?? [];
    }

    private function requireCatalog(Business $b): string
    {
        if (! $b->catalog_id) {
            throw ValidationException::withMessages(['catalog' => 'No catalog is connected.']);
        }

        return $b->catalog_id;
    }

    // ── logo storage ─────────────────────────────────────────────────────────

    private function storeLogoFromUrl(Business $b, string $url): void
    {
        try {
            $res = Http::timeout(30)->get($url);
            if ($res->failed()) {
                throw new \RuntimeException('HTTP '.$res->status());
            }
            $ext = str_contains((string) $res->header('Content-Type'), 'png') ? 'png' : 'jpg';
            $this->storeLogo($b, $res->body(), $ext);
        } catch (\Throwable $e) {
            $b->update(['logo_sync_error' => mb_substr('Could not download the profile picture: '.$e->getMessage(), 0, 255)]);
        }
    }

    private function storeLogo(Business $b, string $bytes, string $ext): void
    {
        $this->deleteStoredLogo($b);
        $path = 'business-logos/'.$b->id.'/'.Str::random(16).'.'.strtolower(preg_replace('/[^a-z0-9]/i', '', $ext) ?: 'jpg');
        Storage::disk('public')->put($path, $bytes);
        $b->update(['logo_url' => Storage::disk('public')->url($path), 'logo_synced_at' => now(), 'logo_sync_error' => null]);
    }

    private function deleteStoredLogo(Business $b): void
    {
        $prefix = rtrim(Storage::disk('public')->url(''), '/').'/';
        if ($b->logo_url && str_starts_with($b->logo_url, $prefix)) {
            Storage::disk('public')->delete(substr($b->logo_url, strlen($prefix)));
        }
    }
}
