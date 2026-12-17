<?php

namespace App\Services\AI;

use App\Models\AiProviderKey;
use App\Models\AiProviderSetting;
use App\Models\AiUsageLog;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * Settings → AI providers: a workspace's own AI keys (stored encrypted, shown only as the last 4
 * characters), its default provider and per-feature overrides, and its token usage report.
 */
class AiProviderService
{
    private const TIMEOUT = 15;

    /** Every catalog provider with the workspace's key state, plus settings and features. */
    public function overview(): array
    {
        $keys = AiProviderKey::query()->get()->keyBy('provider');
        $setting = AiProviderSetting::query()->first();

        return [
            'providers' => collect(AiProviderCatalog::PROVIDERS)
                ->map(fn ($def, $provider) => $this->format($provider, $keys->get($provider)))
                ->values()->all(),
            'settings' => [
                'default_provider' => $setting?->default_provider,
                'feature_overrides' => (object) ($setting?->feature_overrides ?? []),
            ],
            'features' => collect(AiProviderCatalog::FEATURES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()->all(),
            'platform_available' => app(AiProviderResolver::class)->platformTarget() !== null,
        ];
    }

    public function format(string $provider, ?AiProviderKey $key): array
    {
        $def = AiProviderCatalog::get($provider);

        return [
            'provider' => $provider,
            'label' => $def['label'],
            'connected' => $key !== null,
            'is_enabled' => (bool) $key?->is_enabled,
            'key_masked' => $key ? '••••'.$key->key_last4 : null,
            'default_model' => $key ? ($key->default_model ?: $def['models'][0]) : null,
            'models' => $key?->models ?: $def['models'],
            'models_source' => $key?->models ? 'provider' : 'suggested',
            'last_tested_at' => $key?->last_tested_at?->toIso8601String(),
            'last_test_ok' => $key?->last_test_ok,
            'last_error' => $key?->last_error,
            'last_error_at' => $key?->last_error_at?->toIso8601String(),
        ];
    }

    /**
     * Adds or updates a provider. A new or replaced key is checked with the provider first and refused
     * when the provider rejects it. The first key a workspace adds becomes its default provider.
     */
    public function save(string $provider, array $data): array
    {
        $key = AiProviderKey::query()->where('provider', $provider)->first();
        $newKey = isset($data['api_key']) ? trim((string) $data['api_key']) : null;
        if (! $key && ! $newKey) {
            throw ValidationException::withMessages(['api_key' => 'Enter the API key.']);
        }
        $check = null;
        if ($newKey) {
            $check = $this->check($provider, $newKey);
            if ($check['rejected']) {
                throw ValidationException::withMessages(['api_key' => $check['message']]);
            }
        }
        $key ??= new AiProviderKey(['provider' => $provider, 'is_enabled' => true]);
        if ($newKey) {
            $key->fill([
                'api_key' => $newKey,
                'key_last4' => mb_substr($newKey, -4),
                'last_tested_at' => now(),
                'last_test_ok' => $check['ok'],
                'last_error' => $check['ok'] ? null : $check['message'],
                'last_error_at' => $check['ok'] ? null : now(),
            ]);
            if ($check['models']) {
                $key->fill(['models' => $check['models'], 'models_fetched_at' => now()]);
            }
        }
        if (array_key_exists('is_enabled', $data) && $data['is_enabled'] !== null) {
            $key->is_enabled = (bool) $data['is_enabled'];
        }
        if (array_key_exists('default_model', $data)) {
            $key->default_model = $data['default_model'] ? trim((string) $data['default_model']) : null;
        }
        $key->save();

        $setting = AiProviderSetting::query()->firstOrNew();
        if (! $setting->exists || ! $setting->default_provider) {
            $setting->default_provider = $provider;
            $setting->save();
        }

        return $this->format($provider, $key->refresh());
    }

    /** "Test key": reads the provider's model list with the saved key (no tokens spent). */
    public function test(string $provider): array
    {
        $key = AiProviderKey::query()->where('provider', $provider)->firstOrFail();
        $check = $this->check($provider, (string) $key->api_key);
        $key->fill([
            'last_tested_at' => now(),
            'last_test_ok' => $check['ok'],
            'last_error' => $check['ok'] ? null : $check['message'],
            'last_error_at' => $check['ok'] ? null : now(),
        ] + ($check['models'] ? ['models' => $check['models'], 'models_fetched_at' => now()] : []))->save();

        return ['ok' => $check['ok'], 'message' => $check['message'], 'provider' => $this->format($provider, $key->refresh())];
    }

    public function disconnect(string $provider): void
    {
        AiProviderKey::query()->where('provider', $provider)->firstOrFail()->delete();
        $setting = AiProviderSetting::query()->first();
        if ($setting) {
            $overrides = collect($setting->feature_overrides ?? [])->reject(fn ($o) => ($o['provider'] ?? null) === $provider)->all();
            $setting->fill([
                'default_provider' => $setting->default_provider === $provider ? null : $setting->default_provider,
                'feature_overrides' => $overrides ?: null,
            ])->save();
        }
    }

    /** Default provider (null = the platform's AI) and per-feature overrides ({provider, model?} or null). */
    public function updateSettings(array $data): array
    {
        $connected = AiProviderKey::query()->pluck('provider')->all();
        $setting = AiProviderSetting::query()->firstOrNew();
        if (array_key_exists('default_provider', $data)) {
            $default = $data['default_provider'] ?: null;
            if ($default && ! in_array($default, $connected, true)) {
                throw ValidationException::withMessages(['default_provider' => 'Add a key for this provider first.']);
            }
            $setting->default_provider = $default;
        }
        if (array_key_exists('feature_overrides', $data)) {
            $overrides = [];
            foreach ((array) $data['feature_overrides'] as $feature => $o) {
                if (empty($o['provider'])) {
                    continue;
                }
                if (! in_array($o['provider'], $connected, true)) {
                    throw ValidationException::withMessages(["feature_overrides.$feature.provider" => 'Add a key for this provider first.']);
                }
                $overrides[$feature] = ['provider' => $o['provider'], 'model' => ! empty($o['model']) ? trim((string) $o['model']) : null];
            }
            $setting->feature_overrides = $overrides ?: null;
        }
        $setting->save();

        return $this->overview()['settings'];
    }

    /** Fresh model list from the provider (stored on the key), or the suggested list when it can't be read. */
    public function models(string $provider, bool $refresh = false): array
    {
        $key = AiProviderKey::query()->where('provider', $provider)->firstOrFail();
        if ($refresh || ! $key->models) {
            $check = $this->check($provider, (string) $key->api_key);
            if ($check['models']) {
                $key->fill(['models' => $check['models'], 'models_fetched_at' => now()])->save();
            }
        }

        return ['models' => $key->models ?: AiProviderCatalog::get($provider)['models'], 'source' => $key->models ? 'provider' : 'suggested'];
    }

    /**
     * Checks a key against the provider's models endpoint.
     *
     * @return array{ok: bool, rejected: bool, message: string, models: array}
     */
    public function check(string $provider, string $apiKey): array
    {
        $def = AiProviderCatalog::get($provider);
        $base = rtrim($def['base_url'], '/');
        $label = $def['label'];
        try {
            $http = $def['driver'] === 'anthropic'
                ? Http::withHeaders(['x-api-key' => $apiKey, 'anthropic-version' => '2023-06-01'])
                : Http::withToken($apiKey);
            $http = $http->acceptJson()->timeout(self::TIMEOUT);
            // OpenRouter's model list is public, so its key is checked on /key.
            if ($provider === 'openrouter') {
                $auth = $http->get($base.'/key');
                if ($auth->failed()) {
                    return $this->failed($label, $auth);
                }
            }
            $response = $http->get($base.'/models', $def['driver'] === 'anthropic' ? ['limit' => 1000] : []);
        } catch (ConnectionException) {
            return ['ok' => false, 'rejected' => false, 'message' => "Could not reach {$label}. Please try again.", 'models' => []];
        }
        if ($response->failed()) {
            return $this->failed($label, $response);
        }
        $models = AiProviderCatalog::chatModels(collect($response->json('data', []))->pluck('id')->all());

        return ['ok' => true, 'rejected' => false, 'message' => "{$label} accepted the key.", 'models' => $models];
    }

    private function failed(string $label, Response $response): array
    {
        $status = $response->status();
        $detail = $response->json('error.message') ?? $response->json('0.error.message') ?? $response->json('message') ?? 'HTTP '.$status;
        $detail = mb_substr(is_string($detail) ? $detail : json_encode($detail), 0, 300);
        $rejected = in_array($status, [400, 401, 403], true);

        return [
            'ok' => false,
            'rejected' => $rejected,
            'message' => $rejected ? "{$label} rejected the key ({$detail})." : ClaudeClient::ownKeyError($label, null, $status, $detail)->getMessage(),
            'models' => [],
        ];
    }

    /** Token usage for one month (UTC days): totals, by day, by feature, by provider and model. */
    public function usage(?string $month = null): array
    {
        $start = $month ? CarbonImmutable::createFromFormat('Y-m-d H:i:s', $month.'-01 00:00:00', 'UTC') : CarbonImmutable::now('UTC')->startOfMonth();
        $end = $start->addMonth();
        $base = fn () => AiUsageLog::query()->where('created_at', '>=', $start)->where('created_at', '<', $end);
        $sums = 'COUNT(*) as calls, SUM(CASE WHEN status = \'error\' THEN 1 ELSE 0 END) as errors, '
            .'COALESCE(SUM(input_tokens), 0) as input_tokens, COALESCE(SUM(output_tokens), 0) as output_tokens';
        $row = fn ($r) => [
            'calls' => (int) $r->calls, 'errors' => (int) $r->errors,
            'input_tokens' => (int) $r->input_tokens, 'output_tokens' => (int) $r->output_tokens,
        ];

        $totals = $row($base()->selectRaw($sums)->first());
        $byKey = $base()->selectRaw('own_key, '.$sums)->groupBy('own_key')->get()->keyBy(fn ($r) => (int) $r->own_key);
        $empty = ['calls' => 0, 'errors' => 0, 'input_tokens' => 0, 'output_tokens' => 0];

        $days = $base()->selectRaw('DATE(created_at) as day, '.$sums)->groupBy('day')->get()->keyBy(fn ($r) => substr((string) $r->day, 0, 10));
        $byDay = [];
        $last = min($end, CarbonImmutable::now('UTC')->addDay()->startOfDay());
        for ($d = $start; $d < $last; $d = $d->addDay()) {
            $k = $d->toDateString();
            $byDay[] = ['date' => $k] + ($days->has($k) ? $row($days[$k]) : $empty);
        }

        return [
            'month' => $start->format('Y-m'),
            'totals' => $totals + [
                'own_key' => $byKey->has(1) ? $row($byKey[1]) : $empty,
                'platform' => $byKey->has(0) ? $row($byKey[0]) : $empty,
            ],
            'by_day' => $byDay,
            'by_feature' => $base()->selectRaw('feature, '.$sums)->groupBy('feature')->orderByDesc('calls')->get()
                ->map(fn ($r) => ['feature' => $r->feature, 'label' => AiProviderCatalog::FEATURES[$r->feature] ?? 'Other'] + $row($r))->all(),
            'by_model' => $base()->selectRaw('provider, model, own_key, '.$sums)->groupBy('provider', 'model', 'own_key')->orderByDesc('calls')->get()
                ->map(fn ($r) => ['provider' => $r->provider, 'provider_label' => AiProviderCatalog::label($r->provider), 'model' => $r->model, 'own_key' => (bool) $r->own_key] + $row($r))->all(),
        ];
    }
}
