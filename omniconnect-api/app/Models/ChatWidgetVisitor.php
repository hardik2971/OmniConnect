<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One browser that opened a chat widget. Only the hash of its secret is kept. */
class ChatWidgetVisitor extends TenantModel
{
    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['profile' => 'array', 'last_seen_at' => 'datetime'];
    }

    public function widget(): BelongsTo
    {
        return $this->belongsTo(ChatWidget::class, 'chat_widget_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
