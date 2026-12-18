<?php

namespace App\Http\Controllers\Api\V1\Connectors;

use App\Http\Controllers\Controller;
use App\Models\ConnectedAccount;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\Crm\CrmSyncService;
use App\Services\Connectors\MetaPagesService;
use App\Services\Connectors\OAuthAccountService;
use App\Services\Subscriptions\EntitlementService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /connected-accounts: sign in to Meta, Google Calendar, Salesforce and Zoho. */
class ConnectedAccountController extends Controller
{
    public function __construct(private OAuthAccountService $accounts) {}

    public function index(): JsonResponse
    {
        $rows = ConnectedAccount::query()->get()->keyBy('provider');

        return ApiResponse::success(collect(OAuthAccountService::PROVIDERS)->map(fn ($p, $key) => $this->format($key, $rows->get($key)))->values()->all());
    }

    public function start(Request $request, string $provider): JsonResponse
    {
        if (in_array($provider, [OAuthAccountService::SALESFORCE, OAuthAccountService::ZOHO], true)) {
            app(EntitlementService::class)->enforceFeature(Tenant::idOrFail(), 'crm_integrations');
        }

        return $this->run(fn () => ApiResponse::success(['url' => $this->accounts->authUrl($provider, $request->user())]));
    }

    public function finish(Request $request, string $provider): JsonResponse
    {
        $data = $request->validate(['code' => 'required|string|max:2000', 'state' => 'required|string|max:2000', 'server' => 'nullable|string|max:200']);

        return $this->run(fn () => ApiResponse::success(
            $this->format($provider, $this->accounts->finish($provider, $request->user(), $data['code'], $data['state'], $data['server'] ?? null)),
            OAuthAccountService::PROVIDERS[$provider]['label'].' connected'));
    }

    public function disconnect(string $provider): JsonResponse
    {
        $this->accounts->disconnect($provider);

        return ApiResponse::success(null, OAuthAccountService::PROVIDERS[$provider]['label'].' disconnected');
    }

    public function metaPages(MetaPagesService $pages): JsonResponse
    {
        return $this->run(fn () => ApiResponse::success(array_map(fn ($p) => ['id' => $p['id'], 'name' => $p['name'], 'instagram' => $p['instagram']], $pages->all())));
    }

    /** Salesforce and Zoho: the country of numbers saved there without a country code. Google: whose calendar it is. */
    public function settings(Request $request, string $provider): JsonResponse
    {
        $data = $request->validate($provider === OAuthAccountService::GOOGLE_CALENDAR
            ? ['staff_member_id' => ['present', 'nullable', 'uuid', Rule::exists('staff_members', 'id')->where('business_id', Tenant::idOrFail())]]
            : ['country_code' => ['present', 'nullable', 'string', 'regex:/^\d{1,4}$/']]);

        return $this->run(function () use ($provider, $data) {
            $a = $this->accounts->accountOrFail($provider);
            $a->update(['settings' => array_merge($a->settings ?? [], $data)]);

            return ApiResponse::success($this->format($provider, $a), 'Saved');
        });
    }

    public function sync(string $provider, CrmSyncService $crm): JsonResponse
    {
        return $this->run(function () use ($provider, $crm) {
            $a = $this->accounts->accountOrFail($provider);
            $crm->start($a);

            return ApiResponse::success($this->format($provider, $a->fresh()), 'Sync started');
        });
    }

    private function run(callable $do): JsonResponse
    {
        try {
            return $do();
        } catch (ConnectorException $e) {
            return ApiResponse::error($e->getMessage(), $e->status);
        }
    }

    private function format(string $provider, ?ConnectedAccount $a): array
    {
        return ['provider' => $provider, 'label' => OAuthAccountService::PROVIDERS[$provider]['label'], 'configured' => $this->accounts->isConfigured($provider),
            'connected' => $a !== null, 'name' => $a?->name, 'last_error' => $a?->last_error,
            'expires_at' => $a && ! $a->refresh_token_encrypted ? $a->expires_at?->toIso8601String() : null,
            'connected_at' => $a?->created_at?->toIso8601String(), 'last_synced_at' => $a?->last_synced_at?->toIso8601String(),
            'settings' => (object) array_intersect_key($a?->settings ?? [], array_flip(['country_code', 'staff_member_id'])),
            'sync' => isset($a?->settings['sync']) ? array_intersect_key($a->settings['sync'], array_flip(['status', 'error', 'imported', 'exported', 'skipped', 'failed'])) : null];
    }
}
