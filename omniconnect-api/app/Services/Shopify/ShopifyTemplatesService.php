<?php

namespace App\Services\Shopify;

use App\Models\Business;
use App\Models\MessageTemplate;
use App\Services\WhatsApp\WhatsAppCloudService;
use Illuminate\Support\Facades\Log;

/**
 * The built-in Shopify automation templates: status per template, and provisioning (create +
 * submit to Meta via the Graph API, then store in message_templates). Tenant context required.
 */
class ShopifyTemplatesService
{
    private static function stateOf(?string $status): string
    {
        return match (strtoupper((string) $status)) {
            'APPROVED' => 'approved',
            'REJECTED' => 'rejected',
            '' => 'missing',
            default => 'pending',
        };
    }

    public function status(): array
    {
        $byName = [];
        MessageTemplate::query()->orderByDesc('created_at')->get(['name', 'status'])
            ->each(function ($t) use (&$byName) {
                $byName[$t->name] ??= $t->status;
            });

        return array_map(fn (array $def) => [
            'key' => $def['key'],
            'name' => $def['name'],
            'label' => $def['label'],
            'category' => $def['category'],
            'status' => self::stateOf($byName[$def['name']] ?? null),
        ], ShopifyConfig::templateDefinitions());
    }

    /**
     * Create + submit each missing template. Idempotent (existing names are left alone) and
     * best-effort per template. Returns [status list, errors keyed by template name].
     */
    public function ensure(Business $business): array
    {
        $errors = [];
        if (! $business->isChannelConnected() || ! $business->waba_id) {
            throw new ShopifyException('Connect your WhatsApp Business account before creating the Shopify templates.');
        }
        $cloud = app(WhatsAppCloudService::class);

        foreach (ShopifyConfig::templateDefinitions() as $def) {
            if (MessageTemplate::query()->where('name', $def['name'])->exists()) {
                continue;
            }
            try {
                $result = $cloud->graph($business, 'POST', $business->waba_id.'/message_templates', [
                    'name' => $def['name'],
                    'language' => $def['language'],
                    'category' => $def['category'],
                    'components' => $def['components'],
                ]);
                // graph() answers with Meta's body (or, per the brief, ['response' => body]).
                $response = is_array($result['response'] ?? null) ? $result['response'] : (array) $result;
                MessageTemplate::create([
                    'meta_template_id' => isset($response['id']) ? (string) $response['id'] : null,
                    'name' => $def['name'],
                    'language' => $def['language'],
                    'category' => $response['category'] ?? $def['category'],
                    'status' => strtoupper((string) ($response['status'] ?? 'PENDING')),
                    'components' => $def['components'],
                    'parameter_format' => 'positional',
                    'synced_at' => now(),
                ]);
            } catch (\Throwable $e) {
                $errors[$def['name']] = $e->getMessage();
                Log::warning('[Shopify templates] create failed', ['name' => $def['name'], 'error' => $e->getMessage()]);
            }
        }

        return [$this->status(), $errors];
    }
}
