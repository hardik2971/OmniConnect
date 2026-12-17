<?php

namespace App\Models;

/**
 * An email made with the block builder. blocks: [{type: title|text|image|button|divider|footer, …}].
 * Rendered to email-safe HTML by EmailTemplateRenderer, with merge tags such as {{first_name}}.
 */
class EmailTemplate extends TenantModel
{
    protected function casts(): array
    {
        return ['blocks' => 'array'];
    }
}
