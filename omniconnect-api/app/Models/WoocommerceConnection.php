<?php

namespace App\Models;

/** A WooCommerce store linked with the merchant's own REST API keys. One per business. */
class WoocommerceConnection extends TenantModel
{
    public const SOURCE = 'woocommerce';

    /** A run that has not moved for this long was cut off and may be started again. */
    public const STALLED_MINUTES = 10;

    protected $hidden = ['consumer_key_encrypted', 'consumer_secret_encrypted', 'webhook_secret_encrypted', 'webhook_ids'];

    protected function casts(): array
    {
        return [
            'consumer_key_encrypted' => 'encrypted',
            'consumer_secret_encrypted' => 'encrypted',
            'webhook_secret_encrypted' => 'encrypted',
            'webhook_ids' => 'array',
            'order_messages' => 'boolean',
            'sync_started_at' => 'datetime',
            'sync_progress_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }

    public function isSyncing(): bool
    {
        return $this->sync_status === 'running' && $this->sync_progress_at?->gt(now()->subMinutes(self::STALLED_MINUTES));
    }

    /** Ids are only unique inside one store, so rows carry the store's address too. */
    public function externalId(int|string $id): string
    {
        return $this->externalPrefix().$id;
    }

    public function externalPrefix(): string
    {
        $host = preg_replace('#^https?://#', '', $this->store_url);

        return (strlen($host) > 150 ? sha1($host) : $host).'#';
    }
}
