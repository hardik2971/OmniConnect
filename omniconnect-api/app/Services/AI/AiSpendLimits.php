<?php

namespace App\Services\AI;

use App\Enums\Role;
use App\Exceptions\AiSpendLimitException;
use App\Models\AiProviderSetting;
use App\Models\AiUsageLog;
use App\Models\BusinessUser;
use App\Services\Notifications\NotificationService;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Safeguards for a workspace's own AI keys: a monthly cap on tokens and/or cost, overall and per provider.
 * Only calls made with the workspace's own keys count (the platform's AI is capped by the plan instead).
 * Months are calendar months in UTC, like the usage report. Cost = tokens × the prices the workspace entered
 * for the provider (USD per million input / output tokens), as providers' prices differ per model and change.
 *
 * At the warning threshold owners and administrators get one notice per month and scope; at 100% every AI call
 * on those keys stops with a clear message, until the next month or a higher limit.
 *
 * Stored on ai_provider_settings.limits:
 * {warn_percent: int, overall: {max_tokens, max_cost}, providers: {<provider>: {max_tokens, max_cost, input_price, output_price}}}
 */
class AiSpendLimits
{
    public const DEFAULT_WARN = 80;

    public const CURRENCY = 'USD';

    public const LINK = '/settings/ai-providers';

    /** The stored limits, normalised (every key present). */
    public function limits(?string $businessId = null): array
    {
        $businessId ??= Tenant::id();
        $raw = $businessId ? (AiProviderSetting::withoutGlobalScopes()->where('business_id', $businessId)->value('limits') ?? null) : null;
        $raw = is_string($raw) ? (json_decode($raw, true) ?: []) : (array) ($raw ?? []);
        $providers = [];
        foreach ((array) ($raw['providers'] ?? []) as $provider => $p) {
            if (AiProviderCatalog::exists((string) $provider)) {
                $providers[$provider] = self::scope((array) $p, true);
            }
        }

        return [
            'warn_percent' => (int) ($raw['warn_percent'] ?? self::DEFAULT_WARN),
            'overall' => self::scope((array) ($raw['overall'] ?? []), false),
            'providers' => $providers,
        ];
    }

    private static function scope(array $p, bool $prices): array
    {
        $num = fn ($v, bool $int) => $v === null || $v === '' ? null : ($int ? (int) $v : round((float) $v, 4));
        $out = ['max_tokens' => $num($p['max_tokens'] ?? null, true), 'max_cost' => $num($p['max_cost'] ?? null, false)];

        return $prices ? $out + ['input_price' => $num($p['input_price'] ?? null, false), 'output_price' => $num($p['output_price'] ?? null, false)] : $out;
    }

    private static function hasCap(array $scope): bool
    {
        return $scope['max_tokens'] !== null || $scope['max_cost'] !== null;
    }

    /** True when any cap is set (so workspaces without limits skip the usage query). */
    private function anyCap(array $limits): bool
    {
        return self::hasCap($limits['overall']) || collect($limits['providers'])->contains(fn ($p) => self::hasCap($p));
    }

    /**
     * Saves the limits. A cost cap needs the provider's prices: per provider for its own cap, and for every
     * provider with a key for the overall one (else part of the spending would count as free).
     *
     * @param  array{warn_percent?: ?int, overall?: ?array, providers?: ?array}  $data
     */
    public function save(array $data, array $connected): array
    {
        $limits = $this->limits();
        if (array_key_exists('warn_percent', $data)) {
            $limits['warn_percent'] = (int) ($data['warn_percent'] ?? self::DEFAULT_WARN);
        }
        if (array_key_exists('overall', $data)) {
            $limits['overall'] = self::scope((array) ($data['overall'] ?? []), false);
        }
        if (array_key_exists('providers', $data)) {
            $limits['providers'] = [];
            foreach ((array) ($data['providers'] ?? []) as $provider => $p) {
                $scope = self::scope((array) $p, true);
                if (array_filter($scope, fn ($v) => $v !== null)) {
                    $limits['providers'][$provider] = $scope;
                }
            }
        }
        $errors = [];
        $priced = fn (string $provider) => ($limits['providers'][$provider]['input_price'] ?? null) !== null && ($limits['providers'][$provider]['output_price'] ?? null) !== null;
        foreach ($limits['providers'] as $provider => $p) {
            if ($p['max_cost'] !== null && ! $priced($provider)) {
                $errors["providers.$provider.input_price"] = 'Enter the prices of '.AiProviderCatalog::label($provider).' to cap its cost.';
            }
        }
        if ($limits['overall']['max_cost'] !== null) {
            $missing = array_values(array_filter($connected, fn ($provider) => ! $priced($provider)));
            if ($missing) {
                $errors['overall.max_cost'] = 'Enter the prices of '.implode(', ', array_map([AiProviderCatalog::class, 'label'], $missing)).' to cap the total cost.';
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        $setting = AiProviderSetting::query()->firstOrNew();
        $setting->limits = $this->anyCap($limits) || $limits['providers'] || $limits['warn_percent'] !== self::DEFAULT_WARN ? $limits : null;
        $setting->save();

        return $this->status();
    }

    /** Use of the own keys this month against each cap, for the settings page. */
    public function status(?string $businessId = null): array
    {
        $businessId ??= Tenant::idOrFail();
        $limits = $this->limits($businessId);
        $used = $this->used($businessId);
        $providers = collect(array_unique([...array_keys($limits['providers']), ...array_keys($used)]))
            ->filter(fn ($p) => AiProviderCatalog::exists($p))
            ->map(fn ($p) => ['provider' => $p, 'label' => AiProviderCatalog::label($p)] + $this->measure($limits, $used, $p))
            ->values()->all();

        return [
            'month' => CarbonImmutable::now('UTC')->format('Y-m'),
            'currency' => self::CURRENCY,
            'limits' => [
                'warn_percent' => $limits['warn_percent'],
                'overall' => $limits['overall'],
                'providers' => (object) $limits['providers'],
            ],
            'overall' => $this->measure($limits, $used, null),
            'providers' => $providers,
        ];
    }

    /** @throws AiSpendLimitException when a cap that covers this call is reached */
    public function assertAllowed(string $businessId, AiTarget $target): void
    {
        if (! $target->ownKey) {
            return;
        }
        $limits = $this->limits($businessId);
        if (! $this->anyCap($limits)) {
            return;
        }
        $used = $this->used($businessId);
        foreach ([$target->provider, null] as $scope) {
            $m = $this->measure($limits, $used, $scope);
            if ($m['state'] === 'reached') {
                throw new AiSpendLimitException(($scope ? 'The monthly limit you set for '.$target->label() : 'The monthly AI spending limit you set')
                    .' has been reached, so AI features are paused until next month. An administrator can raise it in Settings → AI providers.', $target->provider);
            }
        }
    }

    /** After a call on an own key: tells owners and administrators once a month when a cap passes the warning level or is reached. */
    public function afterCall(string $businessId, AiTarget $target): void
    {
        if (! $target->ownKey) {
            return;
        }
        try {
            $limits = $this->limits($businessId);
            if (! $this->anyCap($limits)) {
                return;
            }
            $used = $this->used($businessId);
            foreach ([$target->provider, null] as $scope) {
                $m = $this->measure($limits, $used, $scope);
                if ($m['state'] === 'ok') {
                    continue;
                }
                $name = $scope ? $target->label() : 'AI';
                $key = 'ai-spend:'.$businessId.':'.($scope ?? 'all').':'.$m['state'].':'.CarbonImmutable::now('UTC')->format('Y-m');
                if (! Cache::add($key, true, now()->addDays(32))) {
                    continue;
                }
                [$title, $body] = $m['state'] === 'reached'
                    ? ["{$name} spending limit reached", "Your own {$name} keys have used all of this month's limit. AI features on them are paused until next month or until the limit is raised."]
                    : ["{$name} spending at {$m['percent']}%", "Your own {$name} keys have used {$m['percent']}% of this month's limit. At 100% AI features on them pause."];
                $admins = self::admins($businessId);
                if ($admins) {
                    app(NotificationService::class)->notify($businessId, $admins, 'system', $title, $body, ['link' => self::LINK]);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('[AI] spending limit check failed', ['business_id' => $businessId, 'error' => $e->getMessage()]);
        }
    }

    /** @return list<string> active owners and administrators */
    public static function admins(string $businessId): array
    {
        return BusinessUser::where('business_id', $businessId)->where('is_active', true)->whereNotNull('accepted_at')->get()
            ->filter(fn (BusinessUser $m) => array_intersect((array) $m->roles, Role::superRoles()))->pluck('user_id')->values()->all();
    }

    /** @return array<string, array{input: int, output: int}> this month's tokens on the own keys, by provider */
    private function used(string $businessId): array
    {
        $start = CarbonImmutable::now('UTC')->startOfMonth();

        return AiUsageLog::withoutGlobalScopes()->where('business_id', $businessId)->where('own_key', true)->where('created_at', '>=', $start)
            ->selectRaw('provider, COALESCE(SUM(input_tokens), 0) as input, COALESCE(SUM(output_tokens), 0) as output')
            ->groupBy('provider')->get()
            ->mapWithKeys(fn ($r) => [$r->provider => ['input' => (int) $r->input, 'output' => (int) $r->output]])->all();
    }

    /** Tokens and cost used against one scope (a provider, or null for all), with percent and state. */
    private function measure(array $limits, array $used, ?string $provider): array
    {
        $scope = $provider ? ($limits['providers'][$provider] ?? self::scope([], true)) : $limits['overall'];
        $rows = $provider ? [$provider => $used[$provider] ?? ['input' => 0, 'output' => 0]] : $used;
        $tokens = 0;
        $cost = 0.0;
        $priced = true;
        foreach ($rows as $p => $u) {
            $tokens += $u['input'] + $u['output'];
            $price = $limits['providers'][$p] ?? null;
            if (($price['input_price'] ?? null) === null || ($price['output_price'] ?? null) === null) {
                $priced = $priced && ($u['input'] + $u['output']) === 0;

                continue;
            }
            $cost += ($u['input'] * $price['input_price'] + $u['output'] * $price['output_price']) / 1_000_000;
        }
        $shares = array_filter([
            $scope['max_tokens'] !== null ? ($scope['max_tokens'] > 0 ? $tokens / $scope['max_tokens'] : 1.0) : null,
            $scope['max_cost'] !== null ? ($scope['max_cost'] > 0 ? $cost / $scope['max_cost'] : 1.0) : null,
        ], fn ($v) => $v !== null);
        $percent = $shares ? (int) floor(max($shares) * 100) : null;

        return [
            'tokens_used' => $tokens,
            'cost_used' => $priced || $cost > 0 ? round($cost, 4) : null,
            'max_tokens' => $scope['max_tokens'],
            'max_cost' => $scope['max_cost'],
            'percent' => $percent,
            'state' => match (true) {
                $percent === null => 'ok',
                $percent >= 100 => 'reached',
                $percent >= $limits['warn_percent'] => 'warning',
                default => 'ok',
            },
        ];
    }
}
