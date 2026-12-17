<?php

namespace App\Models;

/** A workspace's own key for one AI provider. The key is encrypted and never serialised. */
class AiProviderKey extends TenantModel
{
    protected $hidden = ['api_key'];

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'is_enabled' => 'boolean',
            'models' => 'array',
            'models_fetched_at' => 'datetime',
            'last_tested_at' => 'datetime',
            'last_test_ok' => 'boolean',
            'last_error_at' => 'datetime',
        ];
    }
}
