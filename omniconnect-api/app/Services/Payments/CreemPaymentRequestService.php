<?php

namespace App\Services\Payments;

use App\Models\Business;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\CreemPaymentRequest;
use App\Models\Message;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Creem payment requests on the MERCHANT's own Creem account. A single-use request is a checkout
 * session against the shared container product priced with `custom_price`; a multiple-use request
 * gets a product of its own (stays payable). `kind` only decides image-to-scan vs link-to-tap.
 */
class CreemPaymentRequestService
{
    public function __construct(
        private CreemConnectionService $connections,
        private CreemApiService $api,
        private PaymentMessenger $messenger,
    ) {}

    private function query(string $businessId)
    {
        return CreemPaymentRequest::withoutGlobalScope('business')->where('business_id', $businessId);
    }

    private static function clampExpiry(?Carbon $expiresAt): ?Carbon
    {
        if (! $expiresAt) {
            return null;
        }
        $max = now()->addMinutes(CreemConstants::REQUEST_MAX_EXPIRY_MINUTES);

        return $expiresAt->gt($max) ? $max : $expiresAt;
    }

    private static function resolveTaxCategory(array $settings, ?string $requested): array
    {
        $cats = $settings['tax_categories'];
        if ($requested) {
            return in_array($requested, $cats, true)
                ? ['ok' => true, 'category' => $requested]
                : ['ok' => false, 'error' => 'That is not one of the categories this Creem account sells.'];
        }
        if (count($cats) === 1) {
            return ['ok' => true, 'category' => $cats[0]];
        }
        if (! $cats) {
            return ['ok' => false, 'error' => 'Reconnect Creem and choose what you sell before collecting a payment.'];
        }

        return ['ok' => false, 'error' => CreemConstants::TAX_CATEGORY_REQUIRED_MESSAGE];
    }

    public static function returnUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/api/v1/connectors/creem/return';
    }

    /**
     * $input: kind, amount_cents, min_amount_cents, suggested_amount_cents, usage, tax_category, name, description,
     *         expires_at (?Carbon), source, order_id, contact_id, conversation_id, bot_session_id, bot_node_id,
     *         rule_id, created_by, customer_email
     */
    public function create(string $businessId, array $input): array
    {
        $settings = $this->connections->settings($businessId);
        if (! $settings) {
            return ['ok' => false, 'error' => CreemConstants::NOT_CONNECTED_MESSAGE];
        }
        $currency = $settings['currency'];
        $usage = $input['usage'] ?? PaymentConstants::USAGE_SINGLE;
        $amount = isset($input['amount_cents']) ? (int) round($input['amount_cents']) : null;
        if ($amount === null && $usage !== PaymentConstants::USAGE_MULTIPLE) {
            return ['ok' => false, 'error' => 'An amount is required.'];
        }
        if ($amount !== null && $amount < CreemConstants::MIN_CHECKOUT_CENTS) {
            return ['ok' => false, 'error' => 'The amount must be at least '.PaymentsUtil::formatMinor(CreemConstants::MIN_CHECKOUT_CENTS, $currency).'.'];
        }
        if ($amount !== null && $amount > CreemConstants::MAX_CHECKOUT_CENTS) {
            return ['ok' => false, 'error' => 'Creem will not take more than '.PaymentsUtil::formatMinor(CreemConstants::MAX_CHECKOUT_CENTS, $currency).' in one payment.'];
        }
        $floor = $amount === null ? max((int) round($input['min_amount_cents'] ?? CreemConstants::MIN_PRODUCT_PRICE_CENTS), CreemConstants::MIN_PRODUCT_PRICE_CENTS) : null;
        $suggested = $floor === null ? null : max((int) round($input['suggested_amount_cents'] ?? $floor), $floor);
        if ($floor !== null && $floor > CreemConstants::MAX_CHECKOUT_CENTS) {
            return ['ok' => false, 'error' => 'The minimum cannot be more than '.PaymentsUtil::formatMinor(CreemConstants::MAX_CHECKOUT_CENTS, $currency).'.'];
        }

        $resolved = self::resolveTaxCategory($settings, $input['tax_category'] ?? null);
        if (! $resolved['ok']) {
            return $resolved;
        }
        $container = $settings['container_products'][$resolved['category']] ?? null;
        if (empty($container['product_id'])) {
            return ['ok' => false, 'error' => 'Recheck the Creem connection — its product for that category is missing.'];
        }

        $description = mb_substr(trim((string) ($input['description'] ?? '')), 0, 2048);
        $request = new CreemPaymentRequest([
            'kind' => $input['kind'],
            'status' => PaymentConstants::STATUS_ACTIVE,
            'usage' => $usage,
            'amount_cents' => $amount,
            'min_amount_cents' => $floor,
            'suggested_amount_cents' => $suggested,
            'currency' => $currency,
            'tax_category' => $resolved['category'],
            'name' => isset($input['name']) ? (mb_substr(trim((string) $input['name']), 0, 255) ?: null) : null,
            'description' => $description,
            'source' => $input['source'] ?? PaymentConstants::SOURCE_MANUAL,
            'order_id' => $input['order_id'] ?? null,
            'contact_id' => $input['contact_id'] ?? null,
            'conversation_id' => $input['conversation_id'] ?? null,
            'bot_session_id' => $input['bot_session_id'] ?? null,
            'bot_node_id' => $input['bot_node_id'] ?? null,
            'rule_id' => $input['rule_id'] ?? null,
            'expires_at' => self::clampExpiry($input['expires_at'] ?? null),
            'created_by' => $input['created_by'] ?? null,
        ]);
        $request->business_id = $businessId;
        $request->save();

        $metadata = array_filter([
            CreemConstants::META_WABA_ID => $businessId,
            CreemConstants::META_PAYMENT_REQUEST_ID => $request->id,
            CreemConstants::META_SOURCE => $request->source,
            CreemConstants::META_ORDER_ID => $input['order_id'] ?? null,
        ]);

        try {
            if ($usage === PaymentConstants::USAGE_MULTIPLE) {
                $product = $this->api->createProduct($settings['api_key'], array_filter([
                    'name' => mb_substr($request->name ?? $description, 0, 255) ?: 'Payment',
                    'description' => $description ?: 'Payment',
                    'price' => $amount ?? $floor,
                    'currency' => $currency,
                    'tax_category' => $resolved['category'],
                    'tax_mode' => $settings['tax_mode'],
                    'pay_what_you_want' => $amount === null ? true : null,
                    'suggested_price' => $amount === null ? $suggested : null,
                ], fn ($v) => $v !== null), $request->id);
                $request->fill(['provider_product_id' => $product['id'] ?? null, 'checkout_url' => $product['product_url'] ?? null, 'metadata' => $metadata])->save();
            } else {
                $payload = [
                    'product_id' => $container['product_id'],
                    'request_id' => $request->id,
                    'custom_price' => $amount,
                    'success_url' => self::returnUrl(),
                    'metadata' => $metadata,
                ];
                if (! empty($input['customer_email'])) {
                    $payload['customer'] = ['email' => $input['customer_email']];
                }
                $checkout = $this->api->createCheckout($settings['api_key'], $payload, $request->id);
                $request->fill(['provider_checkout_id' => $checkout['id'] ?? null, 'checkout_url' => $checkout['checkout_url'] ?? null, 'metadata' => $metadata])->save();
            }
        } catch (CreemApiException $e) {
            $error = $e->getMessage() ?: 'Creem could not create the payment request.';
            Log::error('[creem-payment-request] create failed', ['business' => $businessId, 'error' => $error]);
            $request->fill(['status' => PaymentConstants::STATUS_CANCELLED, 'close_reason' => 'create_failed', 'last_error' => $error])->save();

            return ['ok' => false, 'error' => $error];
        }

        return ['ok' => true, 'request' => $request];
    }

    public function paginate(string $businessId, array $filters, int $perPage): LengthAwarePaginator
    {
        $q = $this->query($businessId)->with(['contact' => fn ($c) => $c->withoutGlobalScopes()->select('id', 'name', 'country_code', 'phone', 'wa_id')]);
        // UI sends type=link|qr; reference/API clients send kind=payment_link|qr_code.
        $kind = $filters['kind'] ?? match ($filters['type'] ?? null) {
            'link' => 'payment_link', 'qr' => 'qr_code', default => null
        };
        if (! empty($kind)) {
            $q->where('kind', $kind);
        }
        if (! empty($filters['status'])) {
            $q->where('status', $filters['status']);
        }
        if (($search = trim((string) ($filters['search'] ?? ''))) !== '') {
            $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->orWhere('description', 'like', "%{$search}%"));
        }

        return $q->orderByDesc('created_at')->paginate($perPage);
    }

    public function get(string $businessId, string $id): ?CreemPaymentRequest
    {
        return $this->query($businessId)->with([
            'contact' => fn ($c) => $c->withoutGlobalScopes()->select('id', 'name', 'country_code', 'phone', 'wa_id'),
            'payments' => fn ($p) => $p->withoutGlobalScopes()->orderByDesc('created_at'),
        ])->find($id);
    }

    public function markClosed(CreemPaymentRequest $request, string $status, ?string $reason): bool
    {
        $changed = CreemPaymentRequest::withoutGlobalScopes()->whereKey($request->id)
            ->where('status', PaymentConstants::STATUS_ACTIVE)
            ->update(['status' => $status, 'close_reason' => $reason, 'updated_at' => now()]);
        if ($changed > 0) {
            $request->status = $status;
            $request->close_reason = $reason;
        }

        return $changed > 0;
    }

    /** A multiple-use request archives its product at Creem; a single-use checkout has no cancel call. */
    public function closeAtProvider(string $businessId, CreemPaymentRequest $request): array
    {
        if ($request->usage !== PaymentConstants::USAGE_MULTIPLE || ! $request->provider_product_id) {
            return ['ok' => true];
        }
        $apiKey = $this->connections->apiKeyFor($businessId);
        if (! $apiKey) {
            return ['ok' => false, 'error' => CreemConstants::NOT_CONNECTED_MESSAGE];
        }
        try {
            $this->api->archiveProduct($apiKey, $request->provider_product_id);

            return ['ok' => true];
        } catch (CreemApiException $e) {
            return ['ok' => false, 'error' => $e->getMessage() ?: 'Creem would not close this payment request.'];
        }
    }

    private static function posterPath(CreemPaymentRequest $request): string
    {
        return 'payment-qr/creem-poster-'.$request->id.'.png';
    }

    /** Render (once) the branded QR poster PNG for a request; returns the bytes or null. */
    public function qrPng(CreemPaymentRequest $request): ?string
    {
        if (! $request->checkout_url) {
            return null;
        }
        $disk = Storage::disk('public');
        $path = self::posterPath($request);
        if ($disk->exists($path)) {
            return $disk->get($path);
        }
        if (! QrPoster::canRenderPng()) {
            return null;
        }
        try {
            $business = Business::find($request->business_id);
            $png = QrPoster::posterPng($request->checkout_url, array_filter([
                $business?->name,
                $request->amount_cents === null ? null : 'Pay '.PaymentsUtil::formatMinor($request->amount_cents, $request->currency),
                $request->description,
                'Payments are processed securely by Creem',
            ]));
            $disk->put($path, $png);

            return $png;
        } catch (\Throwable $e) {
            Log::error('[creem-payment-request] QR poster render failed', ['id' => $request->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** Public URL of the rendered poster (WhatsApp fetches media by link), or null. */
    public function qrUrl(CreemPaymentRequest $request): ?string
    {
        return $this->qrPng($request) === null ? null : Storage::disk('public')->url(self::posterPath($request));
    }

    public static function defaultText(CreemPaymentRequest $request, ?string $businessName): string
    {
        $amount = $request->amount_cents === null ? 'the amount due' : PaymentsUtil::formatMinor($request->amount_cents, $request->currency);
        $who = $businessName ? " to {$businessName}" : '';
        $what = $request->description ? " for {$request->description}" : '';

        return $request->kind === PaymentConstants::KIND_QR_CODE
            ? "Scan this QR code with your phone to pay {$amount}{$who}{$what}."
            : "Please pay {$amount}{$who}{$what} using this secure link:";
    }

    /** Send into a conversation: QR poster image (caption + link) or text + link. */
    public function sendToConversation(CreemPaymentRequest $request, Conversation $conversation, ?string $text = null, ?User $sender = null): ?Message
    {
        if (! PaymentMessenger::canSend($conversation)) {
            Log::info('[creem-payment-request] send skipped — outside the 24h window', ['request' => $request->id]);

            return null;
        }
        $contact = Contact::withoutGlobalScopes()->find($conversation->contact_id);
        $body = trim((string) $text);
        if ($body !== '') {
            $major = $request->amount_cents === null ? '' : number_format(PaymentsUtil::toMajor($request->amount_cents), 2, '.', '');
            $body = trim(RazorpayPaymentRequestService::renderText($body, [
                'amount' => $major, 'creem_payment_amount' => $major, 'currency' => $request->currency,
                'description' => (string) $request->description, 'creem_payment_url' => (string) $request->checkout_url,
                'payment_url' => (string) $request->checkout_url,
            ], $contact));
        }
        if ($body === '') {
            $body = self::defaultText($request, Business::find($request->business_id)?->name);
        }
        $url = (string) $request->checkout_url;
        $body = trim($url !== '' && ! str_contains($body, $url) ? $body."\n".$url : $body);
        $automated = in_array($request->source, [PaymentConstants::SOURCE_BOT, PaymentConstants::SOURCE_RULE], true);
        $senderType = $automated || ! $sender ? 'bot' : 'user';

        if ($request->kind === PaymentConstants::KIND_QR_CODE) {
            $imageUrl = $this->qrUrl($request);
            if (! $imageUrl) {
                return null;
            }
            $message = $this->messenger->sendImage($conversation, $imageUrl, PaymentsUtil::clampQrCaption($body, $url), $sender, $senderType);
            if ($message && ! $request->image_url) {
                $request->forceFill(['image_url' => $imageUrl])->save();
            }
        } else {
            $message = $this->messenger->sendText($conversation, $body, $sender, $senderType);
        }

        if ($message) {
            $request->forceFill(array_filter([
                'message_id' => $message->id,
                'conversation_id' => $request->conversation_id ?: $conversation->id,
                'contact_id' => $request->contact_id ?: $conversation->contact_id,
            ]))->save();
        }

        return $message;
    }

    /** Creem holds no expiry of its own, so name and expiry are ours alone. */
    public function update(string $businessId, string $id, array $patch): array
    {
        $request = $this->query($businessId)->find($id);
        if (! $request) {
            return ['ok' => false, 'error' => 'Payment request not found.', 'status' => 404];
        }
        if ($request->status !== PaymentConstants::STATUS_ACTIVE) {
            return ['ok' => false, 'error' => 'Only an active payment request can be edited.'];
        }
        if (array_key_exists('name', $patch)) {
            $request->name = mb_substr(trim((string) $patch['name']), 0, 255) ?: null;
        }
        if (array_key_exists('expires_at', $patch)) {
            $request->expires_at = self::clampExpiry($patch['expires_at']);
        }
        $request->save();

        return ['ok' => true, 'request' => $request];
    }

    public function createForRecipients(string $businessId, array $base, array $contactIds, bool $send, ?string $message, ?User $sender = null): array
    {
        $usage = $base['usage'] ?? PaymentConstants::USAGE_SINGLE;
        $shared = $usage === PaymentConstants::USAGE_MULTIPLE;
        $resolver = app(RazorpayPaymentRequestService::class);

        $targets = [];
        foreach ($contactIds as $contactId) {
            $t = $resolver->resolveSendTarget($businessId, null, $contactId, $sender);
            if ($t['ok'] && $t['contact']) {
                $targets[] = $t;
            }
        }
        if (! $targets) {
            return ['ok' => false, 'error' => 'None of those contacts could be found.'];
        }

        $recipients = [];
        $sharedRequest = null;
        foreach ($targets as $t) {
            $contact = $t['contact'];
            $conversation = $t['conversation'];
            $row = ['contact_id' => $contact->id, 'contact_name' => $contact->name, 'creem_payment_request_id' => null, 'sent' => false, 'error' => null];
            $request = $sharedRequest;
            if (! $request) {
                $created = $this->create($businessId, array_merge($base, [
                    'usage' => $usage,
                    'contact_id' => $shared ? null : $contact->id,
                    'conversation_id' => $shared ? null : $conversation?->id,
                ]));
                if (! $created['ok']) {
                    $row['error'] = $created['error'];
                    $recipients[] = $row;
                    if ($shared) {
                        break;
                    }

                    continue;
                }
                $request = $created['request'];
                if ($shared) {
                    $sharedRequest = $request;
                }
            }
            $row['creem_payment_request_id'] = $request->id;
            if ($send) {
                if (! PaymentMessenger::canSend($conversation)) {
                    $row['error'] = CreemConstants::WINDOW_CLOSED_MESSAGE;
                } else {
                    $row['sent'] = PaymentMessenger::delivered($this->sendToConversation($request, $conversation, $message, $sender));
                    if (! $row['sent']) {
                        $row['error'] = 'WhatsApp did not accept the message.';
                    }
                }
            }
            $recipients[] = $row;
        }

        return ['ok' => true, 'shared' => $shared, 'recipients' => $recipients];
    }

    /**
     * Rule/bot entry point: create a Creem payment request for the conversation's contact and send it.
     * $config: kind, amount (major units), tax_category, description, expiry_minutes, message; optional rule_id, bot_session_id, bot_node_id.
     *
     * @throws PaymentRequestException
     */
    public function createForConversation(Conversation $c, array $config, string $source = 'rule'): Model
    {
        $amount = (float) ($config['amount'] ?? 0);
        if (! is_finite($amount) || $amount <= 0) {
            throw new PaymentRequestException('A payment amount is required.');
        }
        if (! PaymentMessenger::canSend($c)) {
            throw new PaymentRequestException(CreemConstants::WINDOW_CLOSED_MESSAGE);
        }
        $contact = Contact::withoutGlobalScopes()->where('business_id', $c->business_id)->find($c->contact_id);
        if (! $contact) {
            throw new PaymentRequestException('Contact not found.');
        }
        $expiry = (int) ($config['expiry_minutes'] ?? 0);
        $taxCategory = in_array($config['tax_category'] ?? null, CreemConstants::TAX_CATEGORIES, true) ? $config['tax_category'] : null;

        $created = $this->create($c->business_id, [
            'kind' => ($config['kind'] ?? '') === PaymentConstants::KIND_PAYMENT_LINK ? PaymentConstants::KIND_PAYMENT_LINK : PaymentConstants::KIND_QR_CODE,
            'amount_cents' => PaymentsUtil::toMinor($amount),
            'tax_category' => $taxCategory,
            'description' => trim((string) ($config['description'] ?? '')) ?: 'Payment of '.number_format($amount, 2, '.', ''),
            'expires_at' => $expiry > 0 ? now()->addMinutes($expiry) : null,
            'source' => in_array($source, PaymentConstants::SOURCES, true) ? $source : PaymentConstants::SOURCE_RULE,
            'contact_id' => $contact->id,
            'conversation_id' => $c->id,
            'rule_id' => $config['rule_id'] ?? null,
            'bot_session_id' => $config['bot_session_id'] ?? null,
            'bot_node_id' => $config['bot_node_id'] ?? null,
            'customer_email' => $contact->email ?: null,
        ]);
        if (! $created['ok']) {
            throw new PaymentRequestException($created['error']);
        }
        $request = $created['request'];
        $message = trim((string) ($config['message'] ?? ''));
        $sent = $this->sendToConversation($request, $c, $message !== '' ? $message : null);
        if (! PaymentMessenger::delivered($sent)) {
            $request->forceFill(['last_error' => 'WhatsApp did not accept the payment request message.'])->save();
        }

        return $request->refresh();
    }

    public static function transform(CreemPaymentRequest $r): array
    {
        $data = $r->toArray();
        $data['amount'] = $r->amount_cents === null ? null : PaymentsUtil::toMajor($r->amount_cents);
        $data['amount_received'] = PaymentsUtil::toMajor($r->amount_received_cents);

        return $data;
    }
}
