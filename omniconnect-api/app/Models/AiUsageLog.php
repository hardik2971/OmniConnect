<?php

namespace App\Models;

/** Tokens used by one AI call, as reported by the provider. */
class AiUsageLog extends TenantModel
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'own_key' => 'boolean',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'duration_ms' => 'integer',
        ];
    }
}
