<?php

namespace App\Services\AI;

/** Where one AI call goes: provider, driver, endpoint base, key and model; ownKey = the workspace's key. */
final class AiTarget
{
    public function __construct(
        public readonly string $provider,
        public readonly string $driver, // anthropic | openai
        public readonly string $baseUrl,
        public readonly string $key,
        public readonly ?string $model,
        public readonly bool $ownKey = false,
        public readonly ?string $keyId = null,
    ) {}

    public function label(): string
    {
        return AiProviderCatalog::label($this->provider);
    }
}
