<?php

namespace App\Http\Controllers\Api\V1\Commerce;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Commerce\CommerceConstants;
use App\Services\Commerce\OrderService;
use App\Services\Payments\PaymentConstants;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Commerce → Orders (WhatsApp catalog orders). */
class OrderController extends Controller
{
    use Concerns;

    public function __construct(private OrderService $orders) {}

    public function index(Request $request): JsonResponse
    {
        return ApiResponse::paginated(
            $this->orders->paginate($request->only(['search', 'status', 'payment_status', 'sort', 'order']), $this->perPage($request)),
            'Orders fetched.'
        );
    }

    /** POST /orders — add an order by hand: a contact, catalog items with quantities, shipping, notes, status. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'contact_id' => ['required', 'uuid'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'uuid'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'shipping_amount' => ['nullable', 'numeric', 'min:0', 'max:'.CommerceConstants::PRODUCT_PRICE_MAX],
            'discount_code' => ['nullable', 'string', 'max:40'],
            'shipping_address' => ['nullable', 'string', 'max:1000'],
            'note' => ['nullable', 'string', 'max:2000'],
            'status' => ['nullable', Rule::in(CommerceConstants::ORDER_STATUSES)],
            'payment_status' => ['nullable', Rule::in([CommerceConstants::PAYMENT_UNPAID, CommerceConstants::PAYMENT_PAID])],
            'payment_method' => ['nullable', Rule::in([CommerceConstants::METHOD_ONLINE, CommerceConstants::METHOD_COD])],
            'notify' => ['nullable', 'boolean'],
        ]);
        $result = $this->orders->createManual($data);
        if (! $result['ok']) {
            return $this->fail($result, 'Failed to create the order.');
        }

        return ApiResponse::created($result['order'], $result['sent'] ? 'Order created and the customer was notified.' : 'Order created.');
    }

    /** POST /orders/export — every order matching the filters; `format=csv` adds a CSV string. */
    public function export(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string'],
            'payment_status' => ['nullable', 'string'],
            'format' => ['nullable', Rule::in(['json', 'csv'])],
        ]);
        $orders = $this->orders->export($data);
        if (($data['format'] ?? 'json') === 'csv') {
            return ApiResponse::success([
                'filename' => 'orders-'.now()->format('Ymd-His').'.csv',
                'content_type' => 'text/csv',
                'csv' => OrderService::toCsv($orders),
                'count' => $orders->count(),
            ], 'Orders exported.');
        }

        return ApiResponse::success($orders, 'Orders exported.');
    }

    public function updateStatus(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(CommerceConstants::ORDER_STATUSES)]]);
        $order = $this->orders->updateStatus($id, $data['status']);

        return $order ? ApiResponse::success($order, 'Order status updated.') : ApiResponse::error('Order not found.', 404);
    }

    public function paymentRequest(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['kind' => ['nullable', Rule::in(PaymentConstants::KINDS)]]);
        $result = $this->orders->createPaymentRequest($id, $data['kind'] ?? null);
        if (! $result['ok']) {
            return $this->fail($result, 'Failed to create the payment request.');
        }

        return ApiResponse::success($result['order'], $result['sent'] ? 'Payment request sent to the customer.' : 'Payment request created.');
    }

    public function refreshPayment(string $id): JsonResponse
    {
        $order = $this->orders->refreshPayment($id);
        if (! $order) {
            return ApiResponse::error('Order not found.', 404);
        }

        return ApiResponse::success($order, $order->payment_status === CommerceConstants::PAYMENT_PAID ? 'Payment confirmed.' : 'No payment received yet.');
    }

    public function refund(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['amount' => ['nullable', 'numeric', 'min:1']]);
        $result = $this->orders->refund($id, isset($data['amount']) ? (float) $data['amount'] : null);

        return $result['ok'] ? ApiResponse::success($result['order'], 'Refund processed.') : $this->fail($result, 'Failed to process refund.');
    }

    public function codCollected(string $id): JsonResponse
    {
        $result = $this->orders->markCodCollected($id);

        return $result['ok'] ? ApiResponse::success($result['order'], 'Order marked as collected.') : $this->fail($result);
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success(Order::with(OrderService::WITH)->findOrFail($id));
    }
}
