<?php

namespace App\Models;

/** Global, app-provided chatbot starter template (not business-scoped, read-only via the API). */
class ChatbotTemplate extends BaseModel
{
    protected function casts(): array
    {
        return [
            'industry' => 'array',
            'flow' => 'array',
            'sort_order' => 'integer',
        ];
    }
}
