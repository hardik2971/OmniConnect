<?php

namespace App\Services\Payments;

use App\Models\Business;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\RazorpayPaymentRequest;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Payment requests — UPI QR codes and payment links created on the MERCHANT's own Razorpay
 * account. The DB row is created first so its id rides along in Razorpay `notes` /
 * `reference_id` and every webhook maps back to it.
 */
class RazorpayPaymentRequestService
{
    public function __construct(
        private RazorpayConnectionService $connections,
        private PaymentMessenger $messenger,
    ) {}

    private function query(string $businessId)
    {
        return RazorpayPaymentRequest::withoutGlobalScope('business')->where('business_id', $businessId);
    }

    /** Whether Razorpay itself holds this request's expiry, or we have to. */
    private static function razorpayOwnsExpiry(string $kind, string $usage): bool
    {
        return $kind !== PaymentConstants::KIND_QR_CODE || $usage === PaymentConstants::USAGE_SINGLE;
    }

    /** Fit a requested expiry into what Razorpay accepts (a multiple-use QR's expiry is ours alone). */
    public static function clampExpiry(string $kind, string $usage, ?Carbon $expiresAt): ?Carbon
    {
        if (! $expiresAt) {
            return null;
        }
        if (! self::razorpayOwnsExpiry($kind, $usage)) {
            return $expiresAt;
        }
        [$min, $max] = $kind === PaymentConstants::KIND_QR_CODE
            ? [PaymentConstants::QR_MIN_CLOSE_BY_SECS, PaymentConstants::QR_MAX_CLOSE_BY_SECS]
            : [PaymentConstants::LINK_MIN_EXPIRE_SECS, PaymentConstants::LINK_MAX_EXPIRE_SECS];
        $now = now()->timestamp;
        $wanted = min(max($expiresAt->timestamp, $now + $min), $now + $max);

        return Carbon::createFromTimestamp($wanted);
    }

    /**
     * Create a QR code or payment link.
     *
     * $input: kind, amount_paise (?int), currency, usage, name, description, expires_at (?Carbon), source,
     *         order_id, contact_id, conversation_id, bot_session_id, bot_node_id, rule_id, created_by,
     *         customer => ['name' => ?, 'contact' => ?]
     *
     * @return array{ok: bool, request?: RazorpayPaymentRequest, error?: string}
     */
    public function create(string $businessId, array $input): array
    {
        $client = $this->connections->clientFor($businessId);
        if (! $client) {
            return ['ok' => false, 'error' => PaymentConstants::NOT_CONNECTED_MESSAGE];
        }
        $kind = $input['kind'];
        if ($kind === PaymentConstants::KIND_QR_CODE && ! $this->connections->isQrCodesEnabled($businessId)) {
            return ['ok' => false, 'error' => PaymentConstants::QR_CODES_DISABLED_MESSAGE];
        }

        $usage = $input['usage'] ?? PaymentConstants::USAGE_SINGLE;
        $amountPaise = isset($input['amount_paise']) ? (int) round($input['amount_paise']) : null;
        $openAmount = $kind === PaymentConstants::KIND_QR_CODE && $usage === PaymentConstants::USAGE_MULTIPLE;
        if ($amountPaise === null && ! $openAmount) {
            return ['ok' => false, 'error' => 'An amount is required.'];
        }
        if ($amountPaise !== null && $amountPaise < PaymentConstants::MIN_PAYMENT_PAISE) {
            return ['ok' => false, 'error' => 'The amount must be at least ₹1.'];
        }
        $currency = strtoupper($input['currency'] ?? 'INR');
        $expiresAt = self::clampExpiry($kind, $usage, $input['expires_at'] ?? null);
        $description = mb_substr(trim((string) ($input['description'] ?? '')), 0, 2048);
        $name = isset($input['name']) ? (mb_substr(trim((string) $input['name']), 0, 255) ?: null) : null;

        $request = new RazorpayPaymentRequest([
            'kind' => $kind,
            'status' => PaymentConstants::STATUS_ACTIVE,
            'usage' => $usage,
            'amount_paise' => $amountPaise,
            'currency' => $currency,
            'name' => $name,
            'description' => $description,
            'source' => $input['source'] ?? PaymentConstants::SOURCE_MANUAL,
            'order_id' => $input['order_id'] ?? null,
            'contact_id' => $input['contact_id'] ?? null,
            'conversation_id' => $input['conversation_id'] ?? null,
            'bot_session_id' => $input['bot_session_id'] ?? null,
            'bot_node_id' => $input['bot_node_id'] ?? null,
            'rule_id' => $input['rule_id'] ?? null,
            'expires_at' => $expiresAt,
            'created_by' => $input['created_by'] ?? null,
        ]);
        $request->business_id = $businessId;
        $request->save();

        $notes = array_filter([
            PaymentConstants::NOTE_WABA_ID => $businessId,
            PaymentConstants::NOTE_PAYMENT_REQUEST_ID => $request->id,
            'source' => $request->source,
            PaymentConstants::NOTE_ORDER_ID => $input['order_id'] ?? null,
        ]);

        $customerContact = trim((string) ($input['customer']['contact'] ?? ''));
        $customer = array_filter([
            'name' => mb_substr(trim((string) ($input['customer']['name'] ?? '')), 0, 255) ?: 'Customer',
            'contact' => $customerContact ?: null,
        ]);

        try {
            if ($kind === PaymentConstants::KIND_QR_CODE) {
                $payload = [
                    'type' => 'upi_qr',
                    'usage' => $usage,
                    'name' => mb_substr($request->name ?? ($description ?: 'Payment'), 0, 255),
                    'fixed_amount' => $amountPaise !== null,
                    'description' => $description,
                    'notes' => $notes,
                ];
                if ($amountPaise !== null) {
                    $payload['payment_amount'] = $amountPaise;
                }
                if ($expiresAt && self::razorpayOwnsExpiry($kind, $usage)) {
                    $payload['close_by'] = $expiresAt->timestamp;
                }
                $qr = $client->createQrCode($payload);
                $request->fill(['provider_id' => $qr['id'] ?? null, 'image_url' => $qr['image_url'] ?? null, 'notes' => $notes])->save();
            } else {
                $payload = [
                    'amount' => $amountPaise,
                    'currency' => $currency,
                    'accept_partial' => false,
                    'description' => $description,
                    'reference_id' => $request->id,
                    'customer' => $customer,
                    'notify' => ['sms' => false, 'email' => false],
                    'reminder_enable' => false,
                    'notes' => $notes,
                ];
                // After paying, Razorpay sends the buyer to our receipt page (status read from our records).
                if ($callback = self::completeUrl($request->id)) {
                    $payload['callback_url'] = $callback;
                    $payload['callback_method'] = 'get';
                }
                if ($expiresAt) {
                    $payload['expire_by'] = $expiresAt->timestamp;
                }
                $link = $client->createPaymentLink($payload);
                $request->fill(['provider_id' => $link['id'] ?? null, 'short_url' => $link['short_url'] ?? null, 'notes' => $notes])->save();
            }
        } catch (RazorpayApiException $e) {
            $error = $e->getMessage() ?: 'Razorpay could not create the payment request.';
            Log::error('[payment-request] create failed', ['business' => $businessId, 'kind' => $kind, 'error' => $error]);
            $request->fill(['status' => PaymentConstants::STATUS_CANCELLED, 'close_reason' => 'create_failed', 'last_error' => $error])->save();

            return ['ok' => false, 'error' => $error];
        }

        return ['ok' => true, 'request' => $request];
    }

    public function paginate(string $businessId, array $filters, int $perPage): LengthAwarePaginator
    {
        $q = $this->query($businessId)->with('contact:id,name,country_code,phone,wa_id');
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
            $q->where(function ($w) use ($search) {
                $w->where('name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('provider_id', 'like', "%{$search}%")
                    ->orWhereHas('contact', fn ($c) => $c->withoutGlobalScopes()->where('name', 'like', "%{$search}%"));
            });
        }

        return $q->orderByDesc('created_at')->paginate($perPage);
    }

    public function get(string $businessId, string $id): ?RazorpayPaymentRequest
    {
        return $this->query($businessId)
            ->with(['contact:id,name,country_code,phone,wa_id', 'payments' => fn ($p) => $p->withoutGlobalScopes()->orderByDesc('created_at')])
            ->find($id);
    }

    /** Terminal state reached without a payment. Atomic on status = active. */
    public function markClosed(RazorpayPaymentRequest $request, string $status, ?string $reason): bool
    {
        $changed = RazorpayPaymentRequest::withoutGlobalScopes()
            ->whereKey($request->id)->where('status', PaymentConstants::STATUS_ACTIVE)
            ->update(['status' => $status, 'close_reason' => $reason, 'updated_at' => now()]);
        if ($changed > 0) {
            $request->status = $status;
            $request->close_reason = $reason;
        }

        return $changed > 0;
    }

    /** Close a QR / cancel a link at Razorpay, then mark it cancelled locally. */
    public function closeAtProvider(string $businessId, string $id): array
    {
        $request = $this->query($businessId)->find($id);
        if (! $request) {
            return ['ok' => false, 'error' => 'Payment request not found.', 'status' => 404];
        }
        if ($request->status !== PaymentConstants::STATUS_ACTIVE) {
            return ['ok' => false, 'error' => 'This payment request is already closed.'];
        }
        if ($request->provider_id) {
            $client = $this->connections->clientFor($businessId);
            if (! $client) {
                return ['ok' => false, 'error' => PaymentConstants::NOT_CONNECTED_MESSAGE];
            }
            try {
                $request->kind === PaymentConstants::KIND_QR_CODE
                    ? $client->closeQrCode($request->provider_id)
                    : $client->cancelPaymentLink($request->provider_id);
            } catch (RazorpayApiException $e) {
                return ['ok' => false, 'error' => $e->getMessage() ?: 'Razorpay could not close the payment request.'];
            }
        }
        $this->markClosed($request, PaymentConstants::STATUS_CANCELLED, 'on_demand');

        return ['ok' => true, 'request' => $request];
    }

    /** The QR image bytes + content type (fetched from Razorpay's CDN), or null. */
    public function qrImage(RazorpayPaymentRequest $request): ?array
    {
        if (! $request->image_url) {
            return null;
        }
        try {
            $res = Http::timeout(15)->withOptions(['allow_redirects' => true])->get($request->image_url);
            if (! $res->successful()) {
                return null;
            }

            return ['body' => $res->body(), 'type' => $res->header('Content-Type') ?: 'image/png'];
        } catch (\Throwable $e) {
            Log::warning('[payment-request] QR image fetch failed', ['id' => $request->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    public static function defaultText(RazorpayPaymentRequest $request, ?string $businessName): string
    {
        $amount = $request->amount_paise === null ? 'the amount due' : PaymentsUtil::formatMinor($request->amount_paise, $request->currency);
        $who = $businessName ? " to {$businessName}" : '';
        $what = $request->description ? " for {$request->description}" : '';

        return $request->kind === PaymentConstants::KIND_QR_CODE
            ? "Scan this QR code with any UPI app to pay {$amount}{$who}{$what}."
            : "Please pay {$amount}{$who}{$what} using this secure link:";
    }

    /** Resolve {{placeholders}} in an agent/bot-written note (request values + contact fields/attributes). */
    public static function renderText(string $text, array $vars, ?Contact $contact): string
    {
        if ($contact) {
            $vars += ['name' => (string) $contact->name, 'contact_name' => (string) $contact->name, 'phone' => (string) $contact->wa_id];
            foreach ((array) ($contact->attributes ?? []) as $k => $v) {
                if (is_scalar($v)) {
                    $vars += [(string) $k => (string) $v];
                }
            }
        }

        return (string) preg_replace_callback('/\{\{\s*([\w.]+)\s*\}\}/', fn ($m) => array_key_exists($m[1], $vars) ? $vars[$m[1]] : $m[0], $text);
    }

    /**
     * Send the request into a conversation — the QR as an image with the text as caption, the
     * link as text + URL. Records the outbound message on the request. Null when outside the window.
     */
    public function sendToConversation(RazorpayPaymentRequest $request, Conversation $conversation, ?string $text = null, ?User $sender = null): ?Message
    {
        if (! PaymentMessenger::canSend($conversation)) {
            Log::info('[payment-request] send skipped — outside the 24h window', ['request' => $request->id]);

            return null;
        }
        $contact = Contact::withoutGlobalScopes()->find($conversation->contact_id);
        $body = trim((string) $text);
        if ($body !== '') {
            $rupees = $request->amount_paise === null ? '' : number_format(PaymentsUtil::toMajor($request->amount_paise), 2, '.', '');
            $body = trim(self::renderText($body, [
                'amount' => $rupees, 'payment_amount' => $rupees, 'currency' => $request->currency,
                'description' => (string) $request->description, 'payment_url' => (string) $request->short_url,
            ], $contact));
        }
        if ($body === '') {
            $body = self::defaultText($request, Business::find($request->business_id)?->name);
        }
        $automated = in_array($request->source, [PaymentConstants::SOURCE_BOT, PaymentConstants::SOURCE_RULE], true);
        $senderType = $automated || ! $sender ? 'bot' : 'user';

        if ($request->kind === PaymentConstants::KIND_QR_CODE) {
            if (! $request->image_url) {
                return null;
            }
            $message = $this->messenger->sendImage($conversation, $request->image_url, mb_substr($body, 0, CreemConstants::QR_CAPTION_MAX_LENGTH), $sender, $senderType);
        } else {
            $url = (string) $request->short_url;
            $full = $url !== '' && ! str_contains($body, $url) ? $body."\n".$url : $body;
            $message = $this->messenger->sendText($conversation, trim($full), $sender, $senderType);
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

    /** Only a multiple-use QR stays payable after the first payment, so only it can be shared. */
    public static function isShareable(string $kind, string $usage): bool
    {
        return $kind === PaymentConstants::KIND_QR_CODE && $usage === PaymentConstants::USAGE_MULTIPLE;
    }

    public static function isExpiryEditable(string $kind, string $usage): bool
    {
        return $kind === PaymentConstants::KIND_PAYMENT_LINK || $usage === PaymentConstants::USAGE_MULTIPLE;
    }

    /** Rename and/or move the expiry of an active request. */
    public function update(string $businessId, string $id, array $patch): array
    {
        $request = $this->query($businessId)->find($id);
        if (! $request) {
            return ['ok' => false, 'error' => 'Payment request not found.', 'status' => 404];
        }
        if ($request->status !== PaymentConstants::STATUS_ACTIVE) {
            return ['ok' => false, 'error' => 'Only an active payment request can be edited.'];
        }
        $changes = [];
        if (array_key_exists('name', $patch)) {
            $changes['name'] = mb_substr(trim((string) $patch['name']), 0, 255) ?: null;
        }
        if (array_key_exists('expires_at', $patch)) {
            if (! self::isExpiryEditable($request->kind, $request->usage)) {
                return ['ok' => false, 'error' => PaymentConstants::EXPIRY_LOCKED_MESSAGE];
            }
            $expiresAt = self::clampExpiry($request->kind, $request->usage, $patch['expires_at']);
            if ($request->kind === PaymentConstants::KIND_PAYMENT_LINK && $request->provider_id) {
                if (! $expiresAt) {
                    return ['ok' => false, 'error' => 'A payment link has to keep an expiry date.'];
                }
                $client = $this->connections->clientFor($businessId);
                if (! $client) {
                    return ['ok' => false, 'error' => PaymentConstants::NOT_CONNECTED_MESSAGE];
                }
                try {
                    $client->editPaymentLink($request->provider_id, ['expire_by' => $expiresAt->timestamp]);
                } catch (RazorpayApiException $e) {
                    return ['ok' => false, 'error' => $e->getMessage() ?: 'Razorpay would not move this link’s expiry.'];
                }
            }
            $changes['expires_at'] = $expiresAt;
        }
        if ($changes) {
            $request->fill($changes)->save();
        }

        return ['ok' => true, 'request' => $request];
    }

    /** `+<digits>` form Razorpay accepts for customer.contact. */
    public static function contactPhone(?Contact $contact): ?string
    {
        $digits = PaymentsUtil::digitsOnly($contact?->wa_id ?: (($contact?->country_code ?? '').($contact?->phone ?? '')));

        return $digits !== '' ? '+'.$digits : null;
    }

    /**
     * Resolve where a request should be sent: a conversation of this business (and its contact),
     * or a contact's latest conversation. With $user, only chats on the channels that teammate may work on count
     * (a chat they may not open reads as not found).
     *
     * @return array{ok: bool, conversation?: ?Conversation, contact?: ?Contact, error?: string}
     */
    public function resolveSendTarget(string $businessId, ?string $conversationId, ?string $contactId, ?User $user = null): array
    {
        $conversation = null;
        if ($conversationId) {
            $conversation = Conversation::withoutGlobalScopes()->where('business_id', $businessId)->accessibleBy($user)->find($conversationId);
            if (! $conversation) {
                return ['ok' => false, 'error' => 'Conversation not found.'];
            }
            $contactId = $conversation->contact_id ?: $contactId;
        }
        $contact = $contactId ? Contact::withoutGlobalScopes()->where('business_id', $businessId)->find($contactId) : null;
        if ($contactId && ! $contact) {
            return ['ok' => false, 'error' => 'Contact not found.'];
        }
        if (! $conversation && $contact) {
            $conversation = Conversation::withoutGlobalScopes()->where('business_id', $businessId)
                ->where('contact_id', $contact->id)->accessibleBy($user)->orderByDesc('updated_at')->first();
        }

        return ['ok' => true, 'conversation' => $conversation, 'contact' => $contact];
    }

    /**
     * Create (and optionally send) a request for several contacts. A shareable request (multiple-use
     * QR) is created once for everyone; anything else gets one request per contact.
     */
    public function createForRecipients(string $businessId, array $base, array $contactIds, bool $send, ?string $message, ?User $sender = null): array
    {
        $usage = $base['usage'] ?? PaymentConstants::USAGE_SINGLE;
        $shared = self::isShareable($base['kind'], $usage);

        $targets = [];
        foreach ($contactIds as $contactId) {
            $t = $this->resolveSendTarget($businessId, null, $contactId, $sender);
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
            /** @var Contact $contact */
            $contact = $t['contact'];
            $conversation = $t['conversation'];
            $row = ['contact_id' => $contact->id, 'contact_name' => $contact->name, 'payment_request_id' => null, 'sent' => false, 'error' => null];

            $request = $sharedRequest;
            if (! $request) {
                $created = $this->create($businessId, array_merge($base, [
                    'usage' => $usage,
                    'contact_id' => $shared ? null : $contact->id,
                    'conversation_id' => $shared ? null : $conversation?->id,
                    'customer' => $shared ? null : ['name' => $contact->name, 'contact' => self::contactPhone($contact)],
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
            $row['payment_request_id'] = $request->id;

            if ($send) {
                if (! PaymentMessenger::canSend($conversation)) {
                    $row['error'] = PaymentConstants::WINDOW_CLOSED_MESSAGE;
                } else {
                    $sent = $this->sendToConversation($request, $conversation, $message, $sender);
                    $row['sent'] = PaymentMessenger::delivered($sent);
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
     * Rule/bot entry point: create a Razorpay payment request for the conversation's contact and
     * send it into the chat. $config = the reference rule-action config:
     * kind (qr_code|payment_link, default qr_code), amount (major units), currency, description,
     * expiry_minutes, message; optional rule_id, bot_session_id, bot_node_id.
     *
     * @throws PaymentRequestException when it cannot be created (not connected, bad amount, window closed…)
     */
    public function createForConversation(Conversation $c, array $config, string $source = 'rule'): Model
    {
        $amount = (float) ($config['amount'] ?? 0);
        if (! is_finite($amount) || $amount <= 0) {
            throw new PaymentRequestException('A payment amount is required.');
        }
        if (! PaymentMessenger::canSend($c)) {
            throw new PaymentRequestException(PaymentConstants::WINDOW_CLOSED_MESSAGE);
        }
        $contact = Contact::withoutGlobalScopes()->where('business_id', $c->business_id)->find($c->contact_id);
        if (! $contact) {
            throw new PaymentRequestException('Contact not found.');
        }
        $expiry = (int) ($config['expiry_minutes'] ?? 0);
        $kind = ($config['kind'] ?? '') === PaymentConstants::KIND_PAYMENT_LINK ? PaymentConstants::KIND_PAYMENT_LINK : PaymentConstants::KIND_QR_CODE;
        $description = trim((string) ($config['description'] ?? '')) ?: 'Payment of ₹'.number_format($amount, 2, '.', '');

        $created = $this->create($c->business_id, [
            'kind' => $kind,
            'amount_paise' => PaymentsUtil::toMinor($amount),
            'currency' => $config['currency'] ?? 'INR',
            'description' => $description,
            'expires_at' => $expiry > 0 ? now()->addMinutes($expiry) : null,
            'source' => in_array($source, PaymentConstants::SOURCES, true) ? $source : PaymentConstants::SOURCE_RULE,
            'contact_id' => $contact->id,
            'conversation_id' => $c->id,
            'rule_id' => $config['rule_id'] ?? null,
            'bot_session_id' => $config['bot_session_id'] ?? null,
            'bot_node_id' => $config['bot_node_id'] ?? null,
            'customer' => ['name' => $contact->name, 'contact' => self::contactPhone($contact)],
        ]);
        if (! $created['ok']) {
            throw new PaymentRequestException($created['error']);
        }
        /** @var RazorpayPaymentRequest $request */
        $request = $created['request'];
        $message = trim((string) ($config['message'] ?? ''));
        $sent = $this->sendToConversation($request, $c, $message !== '' ? $message : null);
        if (! PaymentMessenger::delivered($sent)) {
            $request->forceFill(['last_error' => 'WhatsApp did not accept the payment request message.'])->save();
        }

        return $request->refresh();
    }

    /** API shape of a request. */
    public static function transform(RazorpayPaymentRequest $r): array
    {
        $data = $r->toArray();
        $data['amount'] = $r->amount_paise === null ? null : PaymentsUtil::toMajor($r->amount_paise);
        $data['amount_received'] = PaymentsUtil::toMajor($r->amount_received_paise);

        return $data;
    }

    /** Buyer-facing receipt page (omniconnect-front /pay/complete); null when no front-end URL is set. */
    public static function completeUrl(string $requestId): ?string
    {
        $front = rtrim((string) config('services.frontend_url'), '/');

        return $front ? $front.PaymentConstants::PAYMENT_COMPLETE_PATH.'?'.http_build_query(['provider' => 'razorpay', 'request' => $requestId]) : null;
    }
}
