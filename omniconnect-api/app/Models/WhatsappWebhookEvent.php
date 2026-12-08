<?php

namespace App\Models;

class WhatsappWebhookEvent extends BaseModel
{
    protected $table = 'whatsapp_webhook_events';

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'processed_at' => 'datetime',
        ];
    }
}
