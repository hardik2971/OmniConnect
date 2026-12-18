<?php

namespace App\Http\Controllers\Api\V1\Commerce;

use App\Http\Controllers\Controller;
use App\Services\Payments\PaymentConstants;
use App\Services\Payments\PaymentMessenger;
use App\Services\Payments\PaymentsUtil;
use App\Services\Payments\RazorpayPaymentRequestService;
use App\Services\Payments\RazorpayPaymentService;
use App\Services\Payments\RazorpayReconcileService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** Commerce → Payments (merchant's own Razorpay): QR codes / payment links / transactions. */
class RazorpayPaymentController extends Controller
{
    use Concerns;

    public function __construct(
        private RazorpayPaymentRequestService $requests,
        private RazorpayPaymentService $payments,
    ) {}

    public function summary(): JsonResponse
    {
        return ApiResponse::success($this->payments->summary(Tenant::idOrFail()), 'Payments summary.');
    }

    public function index(Request $request): JsonResponse
    {
        $q = $request->validate([
            'kind' => ['nullable', Rule::in(PaymentConstants::KINDS)],
            'type' => ['nullable', Rule::in(['link', 'qr'])], // UI alias for kind
            'status' => ['nullable', Rule::in(PaymentConstants::REQUEST_STATUSES)],
            'search' => ['nullable', 'string', 'max:255'],
        ]);
        $q = self::normalizeKind($q);

        return ApiResponse::paginated(
            $this->requests->paginate(Tenant::idOrFail(), $q, $this->perPage($request)),
            'Payment requests fetched.',
            fn ($r) => RazorpayPaymentRequestService::transform($r)
        );
    }

    public function show(string $id): JsonResponse
    {
        $request = $this->requests->get(Tenant::idOrFail(), $id);

        return $request ? ApiResponse::success(RazorpayPaymentRequestService::transform($request), 'Payment request fetched.')
            : ApiResponse::error('Payment request not found.', 404);
    }

    /** GET /requests/{id}/qr — the QR image (Razorpay's CDN blocks browser downloads). */
    public function qr(string $id): Response
    {
        $request = $this->requests->get(Tenant::idOrFail(), $id);
        if (! $request) {
            return ApiResponse::error('Payment request not found.', 404);
        }
        $image = $this->requests->qrImage($request);
        if (! $image) {
            return ApiResponse::error('This request has no QR image.', 404);
        }

        return response($image['body'], 200, ['Content-Type' => $image['type'], 'Cache-Control' => 'private, max-age=300']);
    }

    public function transactions(Request $request): JsonResponse
    {
        $q = $request->validate([
            'status' => ['nullable', Rule::in(PaymentConstants::RECORD_STATUSES)],
            'kind' => ['nullable', Rule::in(PaymentConstants::KINDS)],
            'type' => ['nullable', Rule::in(['link', 'qr'])], // UI alias for kind
            'search' => ['nullable', 'string', 'max:255'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $q = self::normalizeKind($q);

        return ApiResponse::paginated($this->payments->paginate(Tenant::idOrFail(), $q, $this->perPage($request)), 'Transactions fetched.');
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
        ]);
        if (array_key_exists('expires_at', $data)) {
            $data['expires_at'] = $data['expires_at'] ? Carbon::parse($data['expires_at']) : null;
        }
        $result = $this->requests->update(Tenant::idOrFail(), $id, $data);
        if (! $result['ok']) {
            return $this->fail($result);
        }

        return ApiResponse::success(RazorpayPaymentRequestService::transform($this->requests->get(Tenant::idOrFail(), $id)), 'Payment request updated.');
    }

    /** POST /requests — create a QR / link (amount in rupees), optionally for several contacts and sent into the chat. */
    public function store(Request $request): JsonResponse
    {
        $body = $request->validate([
            'kind' => ['required', Rule::in(PaymentConstants::KINDS)],
            'amount' => ['nullable', 'numeric', 'min:1'],
            'currency' => ['nullable', Rule::in(['INR'])],
            'usage' => ['nullable', Rule::in(PaymentConstants::USAGES)],
            'name' => ['nullable', 'string', 'max:255'],
            'description' => ['required', 'string', 'min:1', 'max:2048'],
            'expiry_minutes' => ['nullable', 'integer', 'min:2', 'max:'.PaymentConstants::REQUEST_MAX_EXPIRY_MINUTES],
            'expires_at' => ['nullable', 'date'],
            'contact_id' => ['nullable', 'uuid'],
            'contact_ids' => ['nullable', 'array', 'min:1', 'max:50'],
            'contact_ids.*' => ['uuid'],
            'conversation_id' => ['nullable', 'uuid'],
            'send' => ['nullable', 'boolean'],
            'message' => ['nullable', 'string', 'max:1024'],
        ]);
        $businessId = Tenant::idOrFail();
        $user = $request->user();
        $expiresAt = ! empty($body['expires_at']) ? Carbon::parse($body['expires_at'])
            : (! empty($body['expiry_minutes']) ? now()->addMinutes((int) $body['expiry_minutes']) : null);
        $base = [
            'kind' => $body['kind'],
            'amount_paise' => isset($body['amount']) ? PaymentsUtil::toMinor($body['amount']) : null,
            'currency' => $body['currency'] ?? 'INR',
            'usage' => $body['usage'] ?? PaymentConstants::USAGE_SINGLE,
            'name' => $body['name'] ?? null,
            'description' => $body['description'],
            'expires_at' => $expiresAt,
            'source' => PaymentConstants::SOURCE_MANUAL,
            'created_by' => $user->id,
        ];
        $send = (bool) ($body['send'] ?? false);
        $contactIds = ! empty($body['contact_ids']) ? array_values(array_unique($body['contact_ids']))
            : (! empty($body['contact_id']) ? [$body['contact_id']] : []);

        if (count($contactIds) > 1) {
            $result = $this->requests->createForRecipients($businessId, $base, $contactIds, $send, $body['message'] ?? null, $user);
            if (! $result['ok']) {
                return $this->fail($result);
            }
            $delivered = count(array_filter($result['recipients'], fn ($r) => $r['sent']));
            $total = count($result['recipients']);

            return ApiResponse::success($result, $send ? "Payment request sent to {$delivered} of {$total} contacts." : "Created {$total} payment requests.");
        }

        $target = $this->requests->resolveSendTarget($businessId, $body['conversation_id'] ?? null, $contactIds[0] ?? null, $user);
        if (! $target['ok']) {
            return ApiResponse::error($target['error'], 404);
        }
        $conversation = $target['conversation'];
        $contact = $target['contact'];
        if ($send && ! PaymentMessenger::canSend($conversation)) {
            return ApiResponse::error(PaymentConstants::WINDOW_CLOSED_MESSAGE, 400);
        }
        $result = $this->requests->create($businessId, $base + [
            'contact_id' => $contact?->id,
            'conversation_id' => $conversation?->id,
            'customer' => $contact ? ['name' => $contact->name, 'contact' => RazorpayPaymentRequestService::contactPhone($contact)] : null,
        ]);
        if (! $result['ok']) {
            return $this->fail($result);
        }
        $sent = false;
        if ($send && $conversation) {
            $sent = PaymentMessenger::delivered($this->requests->sendToConversation($result['request'], $conversation, $body['message'] ?? null, $user));
        }

        return ApiResponse::created(
            RazorpayPaymentRequestService::transform($this->requests->get($businessId, $result['request']->id)),
            $sent ? 'Payment request sent to the customer.' : 'Payment request created.'
        );
    }

    public function send(Request $request, string $id): JsonResponse
    {
        $body = $request->validate([
            // Either the chat to send into, or the contact whose latest chat it goes to.
            'conversation_id' => ['required_without:contact_id', 'nullable', 'uuid'],
            'contact_id' => ['required_without:conversation_id', 'nullable', 'uuid'],
            'message' => ['nullable', 'string', 'max:1024'],
        ]);
        $businessId = Tenant::idOrFail();
        $paymentRequest = $this->requests->get($businessId, $id);
        if (! $paymentRequest) {
            return ApiResponse::error('Payment request not found.', 404);
        }
        if ($paymentRequest->status !== PaymentConstants::STATUS_ACTIVE) {
            return ApiResponse::error('Only an active payment request can be sent.', 400);
        }
        $target = $this->requests->resolveSendTarget($businessId, $body['conversation_id'] ?? null, $body['contact_id'] ?? null, $request->user());
        if (! $target['ok'] || ! $target['conversation']) {
            return ApiResponse::error($target['error'] ?? 'This contact has no WhatsApp conversation yet. Ask them to message you first.', $target['ok'] ? 400 : 404);
        }
        if (! PaymentMessenger::canSend($target['conversation'])) {
            return ApiResponse::error(PaymentConstants::WINDOW_CLOSED_MESSAGE, 400);
        }
        $message = $this->requests->sendToConversation($paymentRequest, $target['conversation'], $body['message'] ?? null, $request->user());
        if (! PaymentMessenger::delivered($message)) {
            return ApiResponse::error('The payment request could not be sent to WhatsApp.', 502);
        }

        return ApiResponse::success(RazorpayPaymentRequestService::transform($this->requests->get($businessId, $id)), 'Payment request sent.');
    }

    public function close(string $id): JsonResponse
    {
        $result = $this->payments->close(Tenant::idOrFail(), $id);

        return $result['ok'] ? ApiResponse::success(RazorpayPaymentRequestService::transform($result['request']), 'Payment request closed.') : $this->fail($result);
    }

    public function refresh(string $id): JsonResponse
    {
        $businessId = Tenant::idOrFail();
        $request = $this->requests->get($businessId, $id);
        if (! $request) {
            return ApiResponse::error('Payment request not found.', 404);
        }
        app(RazorpayReconcileService::class)->reconcile([$request]);

        return ApiResponse::success(RazorpayPaymentRequestService::transform($this->requests->get($businessId, $id)), 'Payment request refreshed.');
    }

    /** POST /transactions/{id}/refund — `{id}` is the Razorpay payment id (pay_…); amount in rupees, omit for full. */
    public function refund(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['amount' => ['nullable', 'numeric', 'min:1']]);
        $result = $this->payments->refund(Tenant::idOrFail(), $id, isset($data['amount']) ? PaymentsUtil::toMinor($data['amount']) : null);

        return $result['ok'] ? ApiResponse::success($result['payment'] ?? ['refund_id' => $result['refund_id'] ?? null], 'Refund processed.') : $this->fail($result);
    }

    /** Maps the UI's type=link|qr filter onto kind=payment_link|qr_code. */
    private static function normalizeKind(array $q): array
    {
        if (empty($q['kind']) && ! empty($q['type'])) {
            $q['kind'] = $q['type'] === 'qr' ? 'qr_code' : 'payment_link';
        }
        unset($q['type']);

        return $q;
    }
}
