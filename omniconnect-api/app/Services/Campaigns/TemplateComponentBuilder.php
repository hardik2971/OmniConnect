<?php

namespace App\Services\Campaigns;

use App\Models\Contact;
use App\Models\MessageTemplate;

/**
 * Builds the Meta `components` array for a template send (port of the reference campaign.service
 * payload builders + template-send variable mapping). Every send matches the approved template's
 * shape exactly — body parameter count (#132000), media header / dynamic URL buttons / carousel
 * cards (#132012), and the authentication OTP button (#131008).
 *
 * Variables: `{ "body": [...], "header": [...], "buttons": [...] }` or a positional/keyed map
 * (`{ "1": "Asha" }`). A value may reference the recipient: `{{contact.name}}`, `{{contact.phone}}`,
 * `{{contact.email}}`, `{{contact.attributes.<key>}}` — resolved per recipient when a Contact is given.
 */
class TemplateComponentBuilder
{
    /** Stand-in for an empty value — Meta rejects an empty text parameter. */
    public const PARAM_FALLBACK = '—';

    private const RESERVED_SLOTS = ['body', 'header', 'buttons'];

    /** @throws \InvalidArgumentException when an authentication template has no code to send */
    public function build(MessageTemplate $template, ?array $vars = null, ?Contact $contact = null): array
    {
        $vars = $this->resolveContactTokens($vars ?? [], $contact);
        $components = $template->components ?? [];

        if ($this->isAuthentication($template)) {
            $code = $this->authCode($components, $vars);
            if ($code === '') {
                throw new \InvalidArgumentException('Authentication templates need a verification code to send.');
            }

            return [
                ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $code]]],
                ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $code]]],
            ];
        }

        return array_values(array_merge(
            $this->headerComponents($components, $vars),
            $this->bodyComponents($components, $vars),
            $this->urlButtonComponents($components, $vars),
            $this->carouselComponents($components, $vars['cards'] ?? null),
        ));
    }

    /** Body values actually sent, keyed by placeholder name ({ "1": "Asha" }) — for inbox rendering. */
    public function sentBodyVariables(MessageTemplate $template, array $components): ?array
    {
        $body = $this->component($template->components ?? [], 'BODY');
        $names = $this->placeholderNames((string) ($body['text'] ?? ''));
        if (! $names) {
            return null;
        }
        $params = [];
        foreach ($components as $c) {
            if (($c['type'] ?? null) === 'body') {
                $params = $c['parameters'] ?? [];
            }
        }
        $out = [];
        foreach ($names as $i => $name) {
            if (isset($params[$i]['text'])) {
                $out[$name] = $params[$i]['text'];
            }
        }

        return $out ?: null;
    }

    /** Distinct {{placeholder}} names in first-seen order. */
    public function placeholderNames(string $text): array
    {
        preg_match_all('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', $text, $m);

        return array_values(array_unique($m[1] ?? []));
    }

    public function isAuthentication(MessageTemplate $template): bool
    {
        return strtolower((string) $template->category) === 'authentication';
    }

    /** Ordered body values supplied by the caller. */
    public function providedBodyValues(array $vars): array
    {
        if (isset($vars['body']) && is_array($vars['body'])) {
            return array_values($vars['body']);
        }

        return array_values(array_filter(
            $vars,
            fn ($v, $k) => ! in_array($k, self::RESERVED_SLOTS, true) && $k !== 'cards',
            ARRAY_FILTER_USE_BOTH
        ));
    }

    /** Meta rejects a body param that is empty or has newlines/tabs/4+ spaces — coerce to a safe single line. */
    public function sanitize(mixed $value): string
    {
        $text = is_scalar($value) ? (string) $value : '';
        $text = preg_replace('/[\r\n\t]+/', ' ', $text);
        $text = preg_replace('/ {4,}/', '   ', $text);
        $text = trim($text);

        return $text === '' ? self::PARAM_FALLBACK : $text;
    }

    private function component(array $components, string $type): ?array
    {
        foreach ($components as $c) {
            if (strtoupper((string) ($c['type'] ?? '')) === $type) {
                return $c;
            }
        }

        return null;
    }

    private function bodyComponents(array $components, array $vars): array
    {
        $body = $this->component($components, 'BODY');
        $names = $this->placeholderNames((string) ($body['text'] ?? ''));
        if (! $names) {
            return [];
        }
        $samples = $body['example']['body_text'][0] ?? [];
        $provided = $this->providedBodyValues($vars);
        $params = [];
        foreach ($names as $i => $name) {
            $raw = $provided[$i] ?? ($vars[$name] ?? null) ?? ($samples[$i] ?? '');
            $value = trim((string) (is_scalar($raw) ? $raw : ''));
            $params[] = ['type' => 'text', 'text' => $value !== '' ? $this->sanitize($value) : $this->sanitize($samples[$i] ?? '')];
        }

        return [['type' => 'body', 'parameters' => $params]];
    }

    private function headerComponents(array $components, array $vars): array
    {
        $header = $this->component($components, 'HEADER');
        if (! $header) {
            return [];
        }
        $format = strtoupper((string) ($header['format'] ?? (isset($header['text']) ? 'TEXT' : '')));

        if ($format === 'TEXT') {
            $names = $this->placeholderNames((string) ($header['text'] ?? ''));
            if (! $names) {
                return [];
            }
            $samples = $header['example']['header_text'] ?? [];
            $supplied = is_array($vars['header'] ?? null) ? array_values($vars['header']) : [];
            $params = [];
            foreach ($names as $i => $name) {
                $raw = $supplied[$i] ?? ($vars[$name] ?? null) ?? ($samples[$i] ?? '');
                $params[] = ['type' => 'text', 'text' => $this->sanitize($raw === '' ? ($samples[$i] ?? '') : $raw)];
            }

            return [['type' => 'header', 'parameters' => $params]];
        }

        if (! in_array($format, ['IMAGE', 'VIDEO', 'DOCUMENT'], true)) {
            return [];
        }
        $override = is_array($vars['header'] ?? null) ? ($vars['header'][0] ?? null) : ($vars['header'] ?? null);
        $link = trim((string) (is_string($override) && $override !== '' ? $override : ($header['example']['header_handle'][0] ?? '')));
        if ($link === '' || ! preg_match('#^https?://#i', $link)) {
            return [];
        }

        return match ($format) {
            'IMAGE' => [['type' => 'header', 'parameters' => [['type' => 'image', 'image' => ['link' => $link]]]]],
            'VIDEO' => [['type' => 'header', 'parameters' => [['type' => 'video', 'video' => ['link' => $link]]]]],
            default => [['type' => 'header', 'parameters' => [['type' => 'document', 'document' => array_filter([
                'link' => $link,
                'filename' => basename(explode('?', $link)[0]) ?: null,
            ])]]]],
        };
    }

    /** Dynamic URL buttons ({{1}} in the url) on a plain template need their suffix value. */
    private function urlButtonComponents(array $components, array $vars): array
    {
        if ($this->component($components, 'CAROUSEL')) {
            return [];
        }
        $buttons = $this->component($components, 'BUTTONS')['buttons'] ?? [];
        $supplied = is_array($vars['buttons'] ?? null) ? array_values($vars['buttons']) : [];
        $out = [];
        $slot = 0;
        foreach ($buttons as $index => $button) {
            if (strtoupper((string) ($button['type'] ?? '')) !== 'URL') {
                continue;
            }
            $url = (string) ($button['url'] ?? '');
            if (! $this->placeholderNames($url)) {
                continue;
            }
            $value = trim((string) ($supplied[$slot] ?? ''));
            $slot++;
            $out[] = [
                'type' => 'button', 'sub_type' => 'url', 'index' => (string) $index,
                'parameters' => [['type' => 'text', 'text' => $value !== '' ? $value : ($this->dynamicUrlSuffix($url, $button['example'] ?? null) ?: ' ')]],
            ];
        }

        return $out;
    }

    private function carouselComponents(array $components, ?array $cardVars): array
    {
        $cards = $this->component($components, 'CAROUSEL')['cards'] ?? [];
        if (! $cards) {
            return [];
        }
        $built = [];
        foreach (array_values($cards) as $index => $card) {
            $supplied = $cardVars[$index] ?? [];
            $parts = [];
            $header = $this->component($card['components'] ?? [], 'HEADER');
            $format = strtoupper((string) ($header['format'] ?? ''));
            $link = trim((string) ($header['example']['header_handle'][0] ?? ''));
            if ($link !== '' && in_array($format, ['IMAGE', 'VIDEO'], true)) {
                $type = strtolower($format);
                $parts[] = ['type' => 'header', 'parameters' => [['type' => $type, $type => ['link' => $link]]]];
            }
            $body = $this->component($card['components'] ?? [], 'BODY');
            $names = $this->placeholderNames((string) ($body['text'] ?? ''));
            if ($names) {
                $samples = $body['example']['body_text'][0] ?? [];
                $params = [];
                foreach ($names as $i => $_) {
                    $value = trim((string) ($supplied['body'][$i] ?? ''));
                    $params[] = ['type' => 'text', 'text' => $value !== '' ? $value : (($samples[$i] ?? '') ?: ' ')];
                }
                $parts[] = ['type' => 'body', 'parameters' => $params];
            }
            $slot = 0;
            foreach (($this->component($card['components'] ?? [], 'BUTTONS')['buttons'] ?? []) as $bi => $button) {
                $type = strtoupper((string) ($button['type'] ?? ''));
                if ($type === 'QUICK_REPLY') {
                    $parts[] = ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => (string) $bi,
                        'parameters' => [['type' => 'payload', 'payload' => "card-{$index}-btn-{$bi}"]]];
                } elseif ($type === 'URL') {
                    $url = (string) ($button['url'] ?? '');
                    if (! $this->placeholderNames($url)) {
                        continue;
                    }
                    $value = trim((string) ($supplied['buttons'][$slot] ?? ''));
                    $slot++;
                    $parts[] = ['type' => 'button', 'sub_type' => 'url', 'index' => (string) $bi,
                        'parameters' => [['type' => 'text', 'text' => $value !== '' ? $value : ($this->dynamicUrlSuffix($url, $button['example'] ?? null) ?: ' ')]]];
                }
            }
            $built[] = ['card_index' => $index, 'components' => $parts];
        }

        return [['type' => 'carousel', 'cards' => $built]];
    }

    /** Meta wants only the part replacing {{1}}, not the full example URL. */
    private function dynamicUrlSuffix(string $url, mixed $example): string
    {
        $raw = is_array($example) ? (string) ($example[0] ?? '') : (string) ($example ?? '');
        if ($raw === '') {
            return '';
        }
        $at = strpos($url, '{{');
        if ($at === false || $at <= 0) {
            return $raw;
        }
        $prefix = substr($url, 0, $at);

        return str_starts_with($raw, $prefix) ? substr($raw, strlen($prefix)) : $raw;
    }

    private function authCode(array $components, array $vars): string
    {
        foreach ($this->providedBodyValues($vars) as $v) {
            $v = trim((string) (is_scalar($v) ? $v : ''));
            if ($v !== '') {
                return $v;
            }
        }
        $body = $this->component($components, 'BODY');

        return trim((string) ($body['example']['body_text'][0][0] ?? ''));
    }

    private function resolveContactTokens(array $vars, ?Contact $contact): array
    {
        if (! $contact) {
            return $vars;
        }
        array_walk_recursive($vars, function (&$value) use ($contact) {
            if (! is_string($value) || ! str_contains($value, '{{contact.')) {
                return;
            }
            $value = preg_replace_callback('/\{\{\s*contact\.([a-zA-Z0-9_.]+)\s*\}\}/', function ($m) use ($contact) {
                $path = $m[1];
                if (str_starts_with($path, 'attributes.')) {
                    $v = data_get($contact->attributes ?? [], substr($path, 11));
                } else {
                    $v = match ($path) {
                        'name' => $contact->name,
                        'first_name' => explode(' ', trim((string) $contact->name))[0] ?? '',
                        'phone' => $contact->wa_id,
                        'email' => $contact->email,
                        default => null,
                    };
                }

                return is_scalar($v) ? (string) $v : '';
            }, $value);
        });

        return $vars;
    }
}
