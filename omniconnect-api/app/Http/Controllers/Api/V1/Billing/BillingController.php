<?php

namespace App\Http\Controllers\Api\V1\Billing;

use App\Http\Controllers\Controller;
use App\Services\Billing\BillingService;
use App\Services\Billing\MetaChargesService;
use App\Services\Subscriptions\BillingException;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /billing — invoice address and Meta WhatsApp charges. */
class BillingController extends Controller
{
    public function __construct(private readonly BillingService $billing) {}

    public function details(): JsonResponse
    {
        return ApiResponse::success($this->billing->details(Tenant::idOrFail()), 'Billing details retrieved successfully.');
    }

    public function save(Request $request): JsonResponse
    {
        $data = $request->validate(BillingService::rules());

        return ApiResponse::success($this->billing->save(Tenant::idOrFail(), $data), 'Billing details saved successfully.');
    }

    public function charges(Request $request, MetaChargesService $charges): JsonResponse
    {
        $data = $request->validate([
            'from_date' => ['required', 'date_format:Y-m-d'],
            'to_date' => ['required', 'date_format:Y-m-d'],
        ]);
        try {
            $result = $charges->charges(Tenant::idOrFail(), $data['from_date'], $data['to_date']);
        } catch (BillingException $e) {
            return ApiResponse::error($e->getMessage(), $e->status);
        }

        return ApiResponse::success($result, 'Meta charges retrieved successfully.');
    }
}
