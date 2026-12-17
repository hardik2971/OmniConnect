<?php

namespace App\Services\AI;

use App\Models\AiProviderKey;
use App\Models\AiProviderSetting;
use App\Support\Tenant;

/**
 * Decides which AI provider, key and model an AI call uses.
 *
 * Order: the workspace's override for the feature, then its default provider (each only while that
 * provider's key is switched on), then the platform's key from .env exactly as before. A workspace that
 * never added a key has no settings row and always gets the platform target.
 */
class AiProviderResolver
{
    public function resolve(?string $feature = null, ?string $businessId = null): ?AiTarget
    {
        $businessId ??= Tenant::id();

        return ($businessId ? $this->ownTarget($businessId, $feature) : null) ?? $this->platformTarget();
    }

    /** The workspace's own target for a feature, or null when it uses the platform's AI. */
    public function ownTarget(string $businessId, ?string $feature = null): ?AiTarget
    {
        $setting = AiProviderSetting::withoutGlobalScopes()->where('business_id', $businessId)->first();
        if (! $setting) {
            return null;
        }
        $choices = [];
        $override = $feature ? ($setting->feature_overrides[$feature] ?? null) : null;
        if (is_array($override) && ! empty($override['provider'])) {
            $choices[] = [$override['provider'], $override['model'] ?? null];
        }
        if ($setting->default_provider) {
            $choices[] = [$setting->default_provider, null];
        }
        foreach ($choices as [$provider, $model]) {
            if (! AiProviderCatalog::exists($provider)) {
                continue;
            }
            $key = AiProviderKey::withoutGlobalScopes()->where('business_id', $businessId)
                ->where('provider', $provider)->where('is_enabled', true)->first();
            if ($key) {
                return $this->targetFor($key, $model);
            }
        }

        return null;
    }

    public function targetFor(AiProviderKey $key, ?string $model = null): AiTarget
    {
        $def = AiProviderCatalog::get($key->provider);

        return new AiTarget(
            provider: $key->provider,
            driver: $def['driver'],
            baseUrl: $def['base_url'],
            key: (string) $key->api_key,
            model: $model ?: ($key->default_model ?: $def['models'][0]),
            ownKey: true,
            keyId: $key->id,
        );
    }

    /** The platform's key from .env (AI_PROVIDER, ANTHROPIC_*, OPENAI_*), or null when none is set. */
    public function platformTarget(): ?AiTarget
    {
        $provider = self::platformProvider();
        $key = (string) config('services.'.$provider.'.key');
        if ($key === '') {
            return null;
        }
        if ($provider === 'anthropic') {
            return new AiTarget('anthropic', 'anthropic', 'https://api.anthropic.com/v1', $key, config('services.anthropic.model'));
        }
        $base = rtrim((string) config('services.openai.base_url'), '/');

        return new AiTarget('openai', 'openai', $base === '' ? 'https://api.openai.com/v1' : $base, $key, config('services.openai.model'));
    }

    /** AI_PROVIDER when set; otherwise Anthropic if its key is present, else OpenAI if its key is. */
    public static function platformProvider(): string
    {
        $configured = strtolower((string) config('services.ai.provider'));
        if (in_array($configured, ['anthropic', 'openai'], true)) {
            return $configured;
        }

        return config('services.anthropic.key') || ! config('services.openai.key') ? 'anthropic' : 'openai';
    }
}
