<?php

namespace App\Http\Controllers\Api\V1\Commerce;

use App\Http\Controllers\Controller;
use App\Services\Analytics\AnalyticsSupport;
use App\Services\Commerce\AllOrdersService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Commerce → Orders, every store in one list. The per-store lists stay where they are. */
class AllOrdersController extends Controller
{
    use Concerns;

    /** GET /orders/all ?source&payment_status&fulfillment_status&status&search&from_date&to_date&page&per_page */
    public function index(Request $request, AllOrdersService $orders): JsonResponse
    {
        $data = $request->validate([
            'source' => ['nullable', Rule::in(AllOrdersService::SOURCES)],
            'payment_status' => ['nullable', Rule::in(AllOrdersService::PAYMENT)],
            'fulfillment_status' => ['nullable', Rule::in(AllOrdersService::FULFILLMENT)],
            'status' => ['nullable', Rule::in(AllOrdersService::STATUS)],
            'search' => ['nullable', 'string', 'max:255'],
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        if (! empty($data['from_date']) || ! empty($data['to_date'])) {
            // Whole days in the business's time zone; one side alone is open-ended.
            [$from, $to] = AnalyticsSupport::parseRange([
                'from_date' => $data['from_date'] ?? '2000-01-01',
                'to_date' => $data['to_date'] ?? now()->addDay()->toDateString(),
            ]);
            $data['from'] = $from->utc()->format('Y-m-d H:i:s');
            $data['to'] = $to->utc()->format('Y-m-d H:i:s');
        }

        return ApiResponse::paginated($orders->paginate($data, $this->perPage($request), (int) ($data['page'] ?? 1)), 'Orders fetched.');
    }
}
