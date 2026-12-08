<?php

namespace App\Services\Shopify;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\MessageTemplate;
use App\Services\Inbox\ConversationService;
use App\Services\Inbox\OutboundMessageService;
use Illuminate\Support\Facades\Log;

/**
 * Sends the Shopify automation messages through the inbox (OutboundMessageService, sender
 * type `system`) so they land in the customer's thread. Port of shopify-message.service.ts.
 * Must run inside Tenant::run($businessId).
 */
class ShopifyMessageService
{
    private const PARAM_FALLBACK = '—';

    /** Find or create the customer's contact (source "shopify") for an E.164/raw phone. */
    public function findOrCreateContact(string $phone, ?string $name, bool $allowCampaign = false): ?Contact
    {
        $waId = ShopifyPhone::toWaId($phone);
        if (! $waId) {
            return null;
        }
        $contact = Contact::query()->where('wa_id', $waId)->first();
        if ($contact) {
            return $contact;
        }
        [$countryCode, $national] = ShopifyPhone::split($waId);

        return Contact::create([
            'name' => trim((string) $name) ?: $waId,
            'country_code' => $countryCode,
            'phone' => $national,
            'wa_id' => $waId,
            'source' => 'shopify',
            'allow_campaign' => $allowCampaign,
        ]);
    }

    /**
     * Display name for an order's customer: the saved contact's name when it is a real name
     * (not just the number), else the name entered on the order.
     */
    public function resolveDisplayName(?string $phone, ?string $orderName): string
    {
        $waId = $phone ? ShopifyPhone::toWaId($phone) : null;
        if ($waId) {
            $contact = Contact::query()->where('wa_id', $waId)->first();
            $saved = trim((string) $contact?->name);
            if ($saved !== '' && preg_replace('/\D/', '', $saved) !== $waId && $saved !== $waId) {
                return $saved;
            }
        }

        return trim((string) $orderName) ?: 'Customer';
    }

    /** Coerce a body value to a non-empty, single-line string Meta accepts. */
    public static function sanitizeBodyVar(mixed $value): string
    {
        $clean = trim(preg_replace('/ {4,}/', '   ', preg_replace('/[\r\n\t]+/', ' ', (string) $value)));

        return $clean !== '' ? $clean : self::PARAM_FALLBACK;
    }

    /** Body parameters trimmed/padded to the template's own placeholder count. */
    private function bodyParameters(MessageTemplate $template, array $bodyVars): array
    {
        $vars = array_map([self::class, 'sanitizeBodyVar'], $bodyVars);
        $placeholders = ShopifyAutomationService::bodyPlaceholders($template);
        $expected = count($placeholders);
        $hasBody = collect((array) $template->components)->contains(fn ($c) => strtoupper($c['type'] ?? '') === 'BODY');
        if ($hasBody && $expected !== count($vars)) {
            $vars = array_map(fn ($i) => $vars[$i] ?? self::PARAM_FALLBACK, $expected ? range(0, $expected - 1) : []);
        }
        $named = $template->parameter_format === 'named';

        return array_map(function ($value, $i) use ($named, $placeholders) {
            $param = ['type' => 'text', 'text' => $value];
            if ($named && isset($placeholders[$i])) {
                $param['parameter_name'] = $placeholders[$i];
            }

            return $param;
        }, $vars, array_keys($vars));
    }

    /**
     * Send an automation template to a customer by phone.
     *
     * @param  array  $buttonPayloads  quick-reply payloads by button index (COD Confirm/Cancel)
     * @return array{ok: bool, contact_id: ?string, message_id: ?string, error: ?string}
     */
    public function sendTemplate(string $phone, string $customerName, string $templateName, array $bodyVars, array $buttonPayloads = []): array
    {
        $result = ['ok' => false, 'contact_id' => null, 'message_id' => null, 'error' => null];
        if (! ShopifyPhone::toWaId($phone)) {
            return ['error' => 'no_phone'] + $result;
        }
        $template = MessageTemplate::query()->where('name', $templateName)->latest()->first();
        if (! $template) {
            Log::warning('[Shopify] template not found — cannot send', ['template' => $templateName]);

            return ['error' => 'template_missing'] + $result;
        }

        $contact = $this->findOrCreateContact($phone, $customerName);
        if (! $contact) {
            return ['error' => 'no_phone'] + $result;
        }
        $conversation = app(ConversationService::class)->findOrCreateForContact($contact);

        $components = [];
        $params = $this->bodyParameters($template, $bodyVars);
        if ($params) {
            $components[] = ['type' => 'body', 'parameters' => $params];
        }
        foreach ($buttonPayloads as $index => $payload) {
            $components[] = [
                'type' => 'button', 'sub_type' => 'quick_reply', 'index' => (string) $index,
                'parameters' => [['type' => 'payload', 'payload' => $payload]],
            ];
        }

        try {
            $message = app(OutboundMessageService::class)->sendTemplate($conversation, $template, $components, null, 'system');
        } catch (\Throwable $e) {
            Log::warning('[Shopify] template send failed', ['template' => $templateName, 'error' => $e->getMessage()]);

            return ['contact_id' => $contact->id, 'error' => $e->getMessage()] + $result;
        }
        if ($message->status === 'failed') {
            return ['contact_id' => $contact->id, 'message_id' => $message->id, 'error' => $message->error_message ?: 'send_failed'] + $result;
        }

        return ['ok' => true, 'contact_id' => $contact->id, 'message_id' => $message->id, 'error' => null];
    }

    /** Free-form text inside the 24h window (COD acknowledgements). */
    public function sendText(Conversation $conversation, string $text): bool
    {
        try {
            $message = app(OutboundMessageService::class)->sendText($conversation, $text, null, 'system');

            return $message->status !== 'failed';
        } catch (\Throwable $e) {
            Log::warning('[Shopify] text send failed', ['error' => $e->getMessage()]);

            return false;
        }
    }
}
