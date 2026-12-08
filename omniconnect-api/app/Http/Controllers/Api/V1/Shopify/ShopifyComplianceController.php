<?php

namespace App\Http\Controllers\Api\V1\Shopify;

use App\Http\Controllers\Controller;
use App\Services\Shopify\ShopifyComplianceService;
use App\Services\Shopify\ShopifyWebhookService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Shopify's three mandatory compliance (GDPR) webhooks. HMAC-verified with no bypass (review
 * sends a bad signature and expects 401). Answers only once the work is done: 200 on success,
 * 500 on failure so Shopify redelivers (handlers are idempotent).
 */
class ShopifyComplianceController extends Controller
{
    public function __construct(private ShopifyComplianceService $compliance) {}

    private function run(Request $request, string $topic, callable $work): JsonResponse
    {
        if (! ShopifyWebhookService::verifyHmac($request->getContent(), $request->header('X-Shopify-Hmac-Sha256'))) {
            Log::warning('[Shopify compliance] rejected — invalid HMAC', ['topic' => $topic, 'shop' => $request->header('X-Shopify-Shop-Domain')]);

            return ApiResponse::error('Invalid webhook signature.', 401);
        }
        $payload = json_decode($request->getContent(), true);
        try {
            $work(is_array($payload) ? $payload : []);
        } catch (\Throwable $e) {
            Log::error("[Shopify compliance] {$topic} failed", ['error' => $e->getMessage()]);

            return ApiResponse::error('Compliance request could not be processed.', 500);
        }

        return ApiResponse::success(null, 'Compliance request processed.');
    }

    public function customersDataRequest(Request $request): JsonResponse
    {
        return $this->run($request, 'customers/data_request', fn (array $p) => $this->compliance->handleCustomersDataRequest($p));
    }

    public function customersRedact(Request $request): JsonResponse
    {
        return $this->run($request, 'customers/redact', fn (array $p) => $this->compliance->handleCustomersRedact($p));
    }

    public function shopRedact(Request $request): JsonResponse
    {
        return $this->run($request, 'shop/redact', fn (array $p) => $this->compliance->handleShopRedact($p));
    }
}
