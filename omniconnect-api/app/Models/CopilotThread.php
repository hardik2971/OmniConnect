<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/** One chat with the assistant. Only the person who started it can open it. */
class CopilotThread extends TenantModel
{
    protected function casts(): array
    {
        return ['last_message_at' => 'datetime'];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(CopilotMessage::class)->orderBy('position');
    }
}
