<?php

namespace App\Services\Payments;

use App\Models\CreemConnection;
use Illuminate\Support\Facades\Log;

/**
 * A merchant's own Creem account. Creem has no "charge this amount" endpoint, so connecting
 * also provisions one reusable one-time container product per tax category; ad-hoc amounts
 * ride on `custom_price` against those containers.
 */
class CreemConnectionService
{
    public function __construct(private CreemApiService $api) {}

    public function find(string $businessId): ?CreemConnection
    {
        return CreemConnection::withoutGlobalScope('business')->where('business_id', $businessId)->first();
    }

    public static function modeOf(string $apiKey): ?string
    {
        return str_starts_with($apiKey, CreemConstants::TEST_KEY_PREFIX) ? 'Test' : (str_starts_with($apiKey, 'creem_') ? 'Live' : null);
    }

    public static function mask(?string $apiKey): ?string
    {
        return $apiKey ? substr($apiKey, 0, 12).'••••'.substr($apiKey, -4) : null;
    }

    private function decrypted(CreemConnection $conn, string $attribute): ?string
    {
        try {
            $value = $conn->{$attribute};

            return is_string($value) && $value !== '' ? $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function categories(CreemConnection $conn): array
    {
        return is_array($conn->tax_categories) ? array_values($conn->tax_categories) : [];
    }

    private static function containers(CreemConnection $conn): array
    {
        return is_array($conn->container_products) ? $conn->container_products : [];
    }

    public function toStatus(?CreemConnection $conn): array
    {
        if (! $conn) {
            return [
                'connected' => false, 'mode' => null, 'api_key_masked' => null, 'has_webhook_secret' => false,
                'currency' => null, 'tax_categories' => [], 'tax_mode' => null, 'container_products' => (object) [],
                'connected_at' => null, 'last_checked_at' => null, 'last_webhook_at' => null, 'last_webhook_error' => null,
            ];
        }

        return [
            'connected' => true,
            'mode' => $conn->mode,
            'api_key_masked' => self::mask($this->decrypted($conn, 'api_key_encrypted')),
            'has_webhook_secret' => (bool) $conn->getRawOriginal('webhook_secret_encrypted'),
            'currency' => $conn->currency,
            'tax_categories' => self::categories($conn),
            'tax_mode' => $conn->tax_mode,
            'container_products' => (object) self::containers($conn),
            'connected_at' => $conn->created_at?->toIso8601String(),
            'last_checked_at' => $conn->last_checked_at?->toIso8601String(),
            'last_webhook_at' => $conn->last_webhook_at?->toIso8601String(),
            'last_webhook_error' => $conn->last_webhook_error,
        ];
    }

    /** Create the container product per category (reusing existing ones). Doubles as the credential check. */
    private function ensureContainers(string $apiKey, string $businessId, string $currency, string $taxMode, array $categories, array $existing): array
    {
        $products = [];
        foreach ($categories as $category) {
            if (! empty($existing[$category]['product_id'])) {
                $products[$category] = $existing[$category];

                continue;
            }
            try {
                $product = $this->api->createProduct($apiKey, [
                    'name' => CreemConstants::CONTAINER_PRODUCT_NAME,
                    'description' => CreemConstants::CONTAINER_PRODUCT_DESCRIPTION,
                    'price' => CreemConstants::MIN_PRODUCT_PRICE_CENTS,
                    'currency' => $currency,
                    'tax_category' => $category,
                    'tax_mode' => $taxMode,
                ], "creem-container-{$businessId}-{$category}-{$currency}");
                $products[$category] = ['product_id' => $product['id'] ?? null, 'product_url' => $product['product_url'] ?? null];
            } catch (CreemApiException $e) {
                return ['ok' => false, 'error' => $e->getMessage() ?: 'Creem rejected this API key.'];
            }
        }

        return ['ok' => true, 'products' => $products];
    }

    private function archiveContainers(string $apiKey, array $products): void
    {
        foreach ($products as $container) {
            if (empty($container['product_id'])) {
                continue;
            }
            try {
                $this->api->archiveProduct($apiKey, $container['product_id']);
            } catch (CreemApiException $e) {
                Log::warning('[creem-connection] container archive failed', ['product' => $container['product_id'], 'error' => $e->getMessage()]);
            }
        }
    }

    /** Save (or replace) the business's Creem credentials after provisioning containers. */
    public function connect(string $businessId, array $input, ?callable $onAccountChanged = null): array
    {
        $apiKey = trim((string) $input['api_key']);
        $webhookSecret = trim((string) $input['webhook_secret']);
        $categories = array_values(array_unique($input['tax_categories']));
        $currency = $input['currency'];
        $taxMode = $input['tax_mode'];

        $existing = $this->find($businessId);
        $previousKey = $existing ? $this->decrypted($existing, 'api_key_encrypted') : null;
        $reusable = $existing && $previousKey === $apiKey && $existing->currency === $currency ? self::containers($existing) : [];

        $provisioned = $this->ensureContainers($apiKey, $businessId, $currency, $taxMode, $categories, $reusable);
        if (! $provisioned['ok']) {
            return $provisioned;
        }

        if ($existing && $previousKey && $previousKey !== $apiKey) {
            if ($onAccountChanged) {
                $onAccountChanged($businessId);
            }
            $this->archiveContainers($previousKey, self::containers($existing));
        } elseif ($existing && $previousKey === $apiKey) {
            $superseded = array_filter(self::containers($existing), fn ($c, $cat) => ! empty($c['product_id'])
                && ($provisioned['products'][$cat]['product_id'] ?? null) !== $c['product_id'], ARRAY_FILTER_USE_BOTH);
            $this->archiveContainers($apiKey, $superseded);
        }

        $conn = $existing ?? new CreemConnection;
        $conn->business_id = $businessId;
        $conn->fill([
            'mode' => self::modeOf($apiKey),
            'api_key_encrypted' => $apiKey,
            'webhook_secret_encrypted' => $webhookSecret,
            'currency' => $currency,
            'tax_mode' => $taxMode,
            'tax_categories' => $categories,
            'container_products' => $provisioned['products'],
            'last_checked_at' => now(),
        ])->save();

        return ['ok' => true, 'status' => $this->toStatus($conn->fresh())];
    }

    public function recheck(string $businessId): array
    {
        $conn = $this->find($businessId);
        if (! $conn) {
            return ['ok' => false, 'error' => 'No Creem account is connected.'];
        }
        $apiKey = $this->decrypted($conn, 'api_key_encrypted');
        if (! $apiKey) {
            return ['ok' => false, 'error' => 'The stored Creem credentials could not be read.'];
        }
        $provisioned = $this->ensureContainers($apiKey, $businessId, $conn->currency, $conn->tax_mode, self::categories($conn), self::containers($conn));
        $conn->last_checked_at = now();
        if ($provisioned['ok']) {
            $conn->container_products = $provisioned['products'];
        }
        $conn->save();
        if (! $provisioned['ok']) {
            return $provisioned;
        }

        return ['ok' => true, 'status' => $this->toStatus($conn)];
    }

    public function status(string $businessId): array
    {
        return $this->toStatus($this->find($businessId));
    }

    /** Archives the containers before dropping the row, while the key still works. */
    public function disconnect(string $businessId): void
    {
        $conn = $this->find($businessId);
        if (! $conn) {
            return;
        }
        if ($apiKey = $this->decrypted($conn, 'api_key_encrypted')) {
            $this->archiveContainers($apiKey, self::containers($conn));
        }
        $conn->delete();
    }

    public function apiKeyFor(string $businessId): ?string
    {
        $conn = $this->find($businessId);

        return $conn ? $this->decrypted($conn, 'api_key_encrypted') : null;
    }

    /** @return array{api_key: string, currency: string, tax_categories: array, tax_mode: string, container_products: array}|null */
    public function settings(string $businessId): ?array
    {
        $conn = $this->find($businessId);
        $apiKey = $conn ? $this->decrypted($conn, 'api_key_encrypted') : null;
        if (! $apiKey) {
            return null;
        }

        return [
            'api_key' => $apiKey,
            'currency' => $conn->currency,
            'tax_categories' => self::categories($conn),
            'tax_mode' => $conn->tax_mode,
            'container_products' => self::containers($conn),
        ];
    }

    /** Verify the `creem-signature` header (HMAC-SHA256 hex of the raw body) against the business's secret. */
    public function verifyWebhook(string $businessId, string $rawBody, ?string $signature): bool
    {
        if (! $signature) {
            return false;
        }
        $conn = $this->find($businessId);
        $secret = $conn ? $this->decrypted($conn, 'webhook_secret_encrypted') : null;
        if (! $secret) {
            return false;
        }
        $matches = hash_equals(hash_hmac('sha256', $rawBody, $secret), strtolower(trim($signature)));
        $conn->forceFill([
            'last_webhook_at' => now(),
            'last_webhook_error' => $matches ? null : 'A delivery failed signature verification.',
        ])->save();

        return $matches;
    }

    /** Verify the signature Creem appends to success_url (keyed on the API key, sorted query params). */
    public static function verifyRedirectSignature(string $apiKey, array $params): bool
    {
        $signature = $params['signature'] ?? null;
        if (! $signature) {
            return false;
        }
        unset($params['signature']);
        $params = array_filter($params, fn ($v) => $v !== null && $v !== '' && is_scalar($v));
        ksort($params, SORT_STRING);
        $payload = implode('&', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($params), $params));

        return hash_equals(hash_hmac('sha256', $payload, $apiKey), strtolower((string) $signature));
    }
}
