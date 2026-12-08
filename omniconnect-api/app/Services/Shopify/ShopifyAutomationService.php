<?php

namespace App\Services\Shopify;

use App\Models\MessageTemplate;
use App\Models\ShopifyAutomationTemplate;
use Illuminate\Support\Facades\Log;

/**
 * Per-event template configuration (built-in default vs merchant-picked template + variable
 * mapping) and the resolver used by every send. Tenant context required.
 */
class ShopifyAutomationService
{
    private function defaultConfig(string $eventKey): array
    {
        return ['event_key' => $eventKey, 'mode' => 'default', 'template_name' => null, 'variable_mapping' => (object) []];
    }

    /** Every known event with its stored row merged over the default. */
    public function getAutomationTemplates(): array
    {
        $rows = ShopifyAutomationTemplate::query()->get()->keyBy('event_key');

        return array_map(function (array $event) use ($rows) {
            $row = $rows->get($event['key']);
            if (! $row) {
                return $this->defaultConfig($event['key']);
            }
            $custom = $row->mode === 'custom' && $row->template_name;

            return [
                'event_key' => $event['key'],
                'mode' => $custom ? 'custom' : 'default',
                'template_name' => $custom ? $row->template_name : null,
                'variable_mapping' => (object) ($custom && $row->variable_mapping ? $row->variable_mapping : []),
            ];
        }, ShopifyConfig::automationEvents());
    }

    /** Upsert per-event config; unknown event keys are ignored. */
    public function upsertAutomationTemplates(array $items): array
    {
        foreach ($items as $raw) {
            if (! is_array($raw)) {
                continue;
            }
            $eventKey = (string) ($raw['event_key'] ?? '');
            if (! ShopifyConfig::automationEvent($eventKey)) {
                continue;
            }
            $custom = ($raw['mode'] ?? null) === 'custom' && ! empty($raw['template_name']);
            $mapping = [];
            if ($custom && is_array($raw['variable_mapping'] ?? null)) {
                foreach ($raw['variable_mapping'] as $token => $var) {
                    if (is_string($var) && $var !== '') {
                        $mapping[(string) $token] = $var;
                    }
                }
            }
            ShopifyAutomationTemplate::query()->updateOrCreate(['event_key' => $eventKey], [
                'mode' => $custom ? 'custom' : 'default',
                'template_name' => $custom ? (string) $raw['template_name'] : null,
                'variable_mapping' => $mapping,
            ]);
        }

        return $this->getAutomationTemplates();
    }

    /** Ordered, de-duplicated {{…}} tokens of a template's BODY component. */
    public static function bodyPlaceholders(MessageTemplate $template): array
    {
        foreach ((array) $template->components as $component) {
            if (strtoupper($component['type'] ?? '') === 'BODY' && is_string($component['text'] ?? null)) {
                preg_match_all('/\{\{\s*([^}]+?)\s*\}\}/', $component['text'], $m);

                return array_values(array_unique(array_filter($m[1])));
            }
        }

        return [];
    }

    /**
     * What to send for an event: ['template_name' => string, 'body_vars' => string[]].
     * Custom mode fills the merchant template's placeholders from the mapping; falls back to
     * the built-in template if the custom one no longer exists.
     */
    public function resolveSend(string $eventKey, array $ctx): array
    {
        $meta = ShopifyConfig::automationEvent($eventKey);
        if (! $meta) {
            Log::warning('[Shopify automation] unknown event key', ['event' => $eventKey]);

            return ['template_name' => '', 'body_vars' => []];
        }
        $defaultName = ShopifyConfig::TEMPLATES[$meta['template_key']];
        $defaultVars = array_map(fn ($k) => ($ctx[$k] ?? '') !== '' ? (string) $ctx[$k] : '—', $meta['default_vars']);

        $config = ShopifyAutomationTemplate::query()->where('event_key', $eventKey)->first();
        if (! $config || $config->mode !== 'custom' || ! $config->template_name) {
            return ['template_name' => $defaultName, 'body_vars' => $defaultVars];
        }
        $template = MessageTemplate::query()->where('name', $config->template_name)->latest()->first();
        if (! $template) {
            Log::warning('[Shopify automation] custom template not found — using default', ['event' => $eventKey]);

            return ['template_name' => $defaultName, 'body_vars' => $defaultVars];
        }
        $mapping = $config->variable_mapping ?? [];
        $vars = array_map(function ($token) use ($mapping, $ctx) {
            $key = $mapping[$token] ?? null;

            return ($key && ($ctx[$key] ?? '') !== '') ? (string) $ctx[$key] : '—';
        }, self::bodyPlaceholders($template));

        return ['template_name' => $config->template_name, 'body_vars' => $vars];
    }
}
