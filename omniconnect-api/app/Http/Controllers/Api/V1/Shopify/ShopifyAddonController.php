<?php

namespace App\Http\Controllers\Api\V1\Shopify;

use App\Http\Controllers\Controller;
use App\Services\Shopify\ShopifyAddonService;
use App\Services\Shopify\ShopifyException;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The $4.99/month "Shopify automations" add-on billed on the store's Shopify bill. */
class ShopifyAddonController extends Controller
{
    public function __construct(private ShopifyAddonService $addon) {}

    private function guard(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (ShopifyException $e) {
            return ApiResponse::error($e->getMessage(), $e->status >= 500 && $e->status !== 501 ? 502 : $e->status);
        }
    }

    public function show(): JsonResponse
    {
        return ApiResponse::success($this->addon->getState(Tenant::idOrFail()), 'Shopify automations status retrieved.');
    }

    public function start(): JsonResponse
    {
        return $this->guard(fn () => ApiResponse::success(
            $this->addon->startCheckout(Tenant::idOrFail()),
            'Approve the charge in Shopify to turn on Shopify automations.'
        ));
    }

    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate(['addon_id' => ['required', 'uuid']]);

        return $this->guard(function () use ($data) {
            $addon = $this->addon->verify(Tenant::idOrFail(), $data['addon_id']);

            return ApiResponse::success(['id' => $addon->id, 'status' => $addon->status], 'Shopify automations are on.');
        });
    }

    public function cancel(): JsonResponse
    {
        return $this->guard(function () {
            $addon = $this->addon->cancel(Tenant::idOrFail());

            return ApiResponse::success(['id' => $addon->id, 'status' => $addon->status], 'Shopify automations cancelled.');
        });
    }
}
