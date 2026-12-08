<?php

namespace App\Services\Inbox;

use App\Models\Contact;
use App\Models\MessageTemplate;
use Illuminate\Validation\ValidationException;

/**
 * Builds Meta send components for an inbox template send from `variables`
 * ({ "1": "Asha" } / { body: [...], header: [...], buttons: [...] } / named params).
 * Delegates to the shared campaign builder when present (exact Meta shape incl. media headers,
 * URL buttons, carousels, auth OTP); otherwise builds header/body text parameters itself.
 */
class TemplateParams
{
    public function build(MessageTemplate $template, array $variables, ?Contact $contact = null): array
    {
        $shared = 'App\\Services\\Campaigns\\TemplateComponentBuilder';
        if (class_exists($shared)) {
            try {
                return app($shared)->build($template, $variables, $contact);
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withMessages(['template.variables' => $e->getMessage()]);
            }
        }

        return $this->basic($template, $variables);
    }

    private function basic(MessageTemplate $template, array $variables): array
    {
        $out = [];
        $named = $template->parameter_format === 'named';
        foreach ($template->components ?? [] as $c) {
            $type = strtoupper($c['type'] ?? '');
            if (! in_array($type, ['HEADER', 'BODY'], true)) {
                continue;
            }
            if ($type === 'HEADER' && strtoupper($c['format'] ?? 'TEXT') !== 'TEXT') {
                $link = $variables['header'][0] ?? $variables['header_url'] ?? null;
                if (! $link) {
                    throw ValidationException::withMessages(['template.variables.header' => 'This template needs a header media URL.']);
                }
                $fmt = strtolower($c['format']);
                $out[] = ['type' => 'header', 'parameters' => [['type' => $fmt, $fmt => ['link' => $link]]]];

                continue;
            }
            preg_match_all('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', (string) ($c['text'] ?? ''), $m);
            $names = array_values(array_unique($m[1] ?? []));
            if (! $names) {
                continue;
            }
            $source = $type === 'BODY' ? ($variables['body'] ?? $variables) : ($variables['header'] ?? []);
            $params = [];
            foreach ($names as $i => $name) {
                $value = $source[$name] ?? $source[$i] ?? null;
                if ($value === null || trim((string) $value) === '') {
                    throw ValidationException::withMessages(['template.variables' => "Missing value for {{{$name}}}."]);
                }
                $p = ['type' => 'text', 'text' => (string) $value];
                if ($named) {
                    $p['parameter_name'] = $name;
                }
                $params[] = $p;
            }
            $out[] = ['type' => strtolower($type), 'parameters' => $params];
        }

        return $out;
    }
}
