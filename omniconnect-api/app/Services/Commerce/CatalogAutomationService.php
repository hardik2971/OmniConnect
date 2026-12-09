<?php

namespace App\Services\Commerce;

use App\Exceptions\WhatsAppException;
use App\Models\Business;
use App\Models\CatalogOrderAutomationTemplate;
use App\Models\CatalogOrderSetting;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\MessageTemplate;
use App\Services\Inbox\ConversationService;
use App\Services\Payments\PaymentMessenger;
use App\Services\WhatsApp\WhatsAppCloudService;
use Illuminate\Support\Facades\Log;

/**
 * Catalog-order notification automations (order-automations): per-business toggles, built-in
 * template provisioning, per-event custom template config, and the resolve+send engine
 * (approved template if enabled, else free-form fallback inside the 24h window).
 * All methods run in the current Tenant context.
 */
class CatalogAutomationService
{
    public function __construct(private PaymentMessenger $messenger) {}

    private static function stateOf(?string $status): string
    {
        return match (strtoupper((string) $status)) {
            'APPROVED' => 'approved',
            'REJECTED' => 'rejected',
            '' => 'missing',
            default => 'pending',
        };
    }

    public function templatesStatus(): array
    {
        $byName = [];
        foreach (MessageTemplate::orderByDesc('created_at')->get(['name', 'status']) as $t) {
            $byName[$t->name] ??= $t->status;
        }

        return array_map(fn ($def) => [
            'key' => $def['key'],
            'name' => $def['name'],
            'label' => $def['label'],
            'category' => CommerceConstants::TEMPLATE_CATEGORY,
            'status' => self::stateOf($byName[$def['name']] ?? null),
        ], CommerceConstants::templateDefinitions());
    }

    /** Create + submit each missing built-in template to Meta (idempotent, best-effort per template). */
    public function provisionTemplates(Business $business): array
    {
        foreach (CommerceConstants::templateDefinitions() as $def) {
            if (MessageTemplate::where('name', $def['name'])->exists()) {
                continue;
            }
            $template = MessageTemplate::create([
                'name' => $def['name'],
                'language' => CommerceConstants::TEMPLATE_LANGUAGE,
                'category' => CommerceConstants::TEMPLATE_CATEGORY,
                'status' => 'DRAFT',
                'components' => $def['components'],
                'parameter_format' => 'positional',
            ]);
            if (! $business->waba_id) {
                continue;
            }
            try {
                $res = app(WhatsAppCloudService::class)->graph($business, 'POST', $business->waba_id.'/message_templates', [
                    'name' => $def['name'],
                    'language' => CommerceConstants::TEMPLATE_LANGUAGE,
                    'category' => CommerceConstants::TEMPLATE_CATEGORY,
                    'components' => $def['components'],
                ]);
                $response = $res['response'] ?? $res; // graph() returns the decoded Graph body
                $template->forceFill([
                    'meta_template_id' => $response['id'] ?? null,
                    'status' => strtoupper($response['status'] ?? 'PENDING'),
                ])->save();
            } catch (WhatsAppException|\Throwable $e) {
                Log::warning('[catalog templates] submit to Meta failed', ['name' => $def['name'], 'error' => $e->getMessage()]);
                $template->forceFill(['rejected_reason' => mb_substr($e->getMessage(), 0, 255)])->save();
            }
        }

        return $this->templatesStatus();
    }

    public function settings(): array
    {
        $row = CatalogOrderSetting::first();
        $out = CommerceConstants::DEFAULT_CATALOG_SETTINGS;
        if ($row) {
            foreach (array_keys($out) as $k) {
                $out[$k] = (bool) $row->{$k};
            }
        }

        return $out;
    }

    public function updateSettings(array $patch): array
    {
        $next = $this->settings();
        foreach (array_keys($next) as $k) {
            if (array_key_exists($k, $patch) && is_bool($patch[$k])) {
                $next[$k] = $patch[$k];
            }
        }
        $row = CatalogOrderSetting::first() ?? new CatalogOrderSetting;
        $row->fill($next)->save();

        return $next;
    }

    public function automationTemplates(): array
    {
        $rows = CatalogOrderAutomationTemplate::all()->keyBy('event_key');
        $out = [];
        foreach (array_keys(CommerceConstants::EVENTS) as $key) {
            $row = $rows->get($key);
            $custom = $row && $row->mode === 'custom' && $row->template_name;
            $out[] = [
                'event_key' => $key,
                'mode' => $custom ? 'custom' : 'default',
                'template_name' => $custom ? $row->template_name : null,
                'variable_mapping' => (object) ($custom ? ($row->variable_mapping ?? []) : []),
                'available_vars' => CommerceConstants::EVENTS[$key]['available_vars'],
            ];
        }

        return $out;
    }

    public function upsertAutomationTemplates(array $items): array
    {
        foreach ($items as $raw) {
            $key = (string) ($raw['event_key'] ?? '');
            if (! isset(CommerceConstants::EVENTS[$key])) {
                continue;
            }
            $custom = ($raw['mode'] ?? null) === 'custom' && ! empty($raw['template_name']);
            $mapping = [];
            if ($custom && is_array($raw['variable_mapping'] ?? null)) {
                foreach ($raw['variable_mapping'] as $k => $v) {
                    if (is_string($v) && $v !== '') {
                        $mapping[(string) $k] = $v;
                    }
                }
            }
            $row = CatalogOrderAutomationTemplate::firstOrNew(['event_key' => $key]);
            $row->fill([
                'mode' => $custom ? 'custom' : 'default',
                'template_name' => $custom ? (string) $raw['template_name'] : null,
                'variable_mapping' => $mapping,
            ])->save();
        }

        return $this->automationTemplates();
    }

    /** @return string[] ordered unique {{…}} tokens in the template BODY */
    private static function bodyPlaceholders(MessageTemplate $template): array
    {
        foreach ((array) $template->components as $c) {
            if (strtoupper($c['type'] ?? '') === 'BODY' && is_string($c['text'] ?? null)) {
                preg_match_all('/\{\{([^}]+)\}\}/', $c['text'], $m);

                return array_values(array_unique(array_filter(array_map('trim', $m[1]))));
            }
        }

        return [];
    }

    /** @return array{template: ?MessageTemplate, vars: string[]} */
    public function resolveSend(string $eventKey, array $ctx): array
    {
        $meta = CommerceConstants::EVENTS[$eventKey] ?? null;
        if (! $meta) {
            return ['template' => null, 'vars' => []];
        }
        $defaultVars = array_map(fn ($k) => ($ctx[$k] ?? '') !== '' ? (string) $ctx[$k] : '—', $meta['default_vars']);
        $default = fn () => ['template' => MessageTemplate::where('name', $meta['template'])->orderByDesc('created_at')->first(), 'vars' => $defaultVars];

        $config = CatalogOrderAutomationTemplate::where('event_key', $eventKey)->first();
        if (! $config || $config->mode !== 'custom' || ! $config->template_name) {
            return $default();
        }
        $template = MessageTemplate::where('name', $config->template_name)->orderByDesc('created_at')->first();
        if (! $template) {
            return $default();
        }
        $mapping = $config->variable_mapping ?? [];
        $vars = array_map(function ($token) use ($mapping, $ctx) {
            $key = $mapping[$token] ?? null;

            return $key && ($ctx[$key] ?? '') !== '' ? (string) $ctx[$key] : '—';
        }, self::bodyPlaceholders($template));

        return ['template' => $template, 'vars' => $vars];
    }

    /**
     * Fire a catalog-order automation. $args: ctx (array), conversation_id, contact_id, fallback_text.
     *
     * @return array{sent: bool, message_id: ?string, via: ?string}
     */
    public function notify(string $eventKey, array $args): array
    {
        $notSent = ['sent' => false, 'message_id' => null, 'via' => null];
        $meta = CommerceConstants::EVENTS[$eventKey] ?? null;
        if (! $meta || ! ($this->settings()[$meta['setting']] ?? false)) {
            return $notSent;
        }

        $conversation = ! empty($args['conversation_id']) ? Conversation::find($args['conversation_id']) : null;
        if (! $conversation && ! empty($args['contact_id']) && ($contact = Contact::find($args['contact_id']))) {
            try {
                $conversation = app(ConversationService::class)->findOrCreateForContact($contact);
            } catch (\Throwable $e) {
                Log::warning('[catalog automation] conversation resolve failed', ['error' => $e->getMessage()]);
            }
        }
        if (! $conversation) {
            return $notSent;
        }

        ['template' => $template, 'vars' => $vars] = $this->resolveSend($eventKey, $args['ctx'] ?? []);
        if ($template && strtoupper((string) $template->status) === 'APPROVED') {
            $components = $vars ? [['type' => 'body', 'parameters' => array_map(fn ($v) => ['type' => 'text', 'text' => $v], $vars)]] : [];
            $message = $this->messenger->sendTemplate($conversation, $template, $components);
            if (PaymentMessenger::delivered($message)) {
                return ['sent' => true, 'message_id' => $message->id, 'via' => 'template'];
            }
            Log::warning('[catalog automation] template send failed — falling back', ['event' => $eventKey]);
        }

        if (! empty($args['fallback_text']) && PaymentMessenger::canSend($conversation)) {
            $message = $this->messenger->sendText($conversation, $args['fallback_text']);
            if (PaymentMessenger::delivered($message)) {
                return ['sent' => true, 'message_id' => null, 'via' => 'text'];
            }
        }

        return $notSent;
    }
}
