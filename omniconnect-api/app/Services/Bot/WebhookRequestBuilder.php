<?php

namespace App\Services\Bot;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Builds and runs a chatbot webhook node's HTTP request, and maps its JSON response
 * onto session variables / contact attributes. Shared by the bot engine and the
 * "test webhook" endpoint, so a passing test is the same request the flow makes.
 */
class WebhookRequestBuilder
{
    public const TIMEOUT_SECONDS = 15;

    public const MAX_RESPONSE_BYTES = 262144;

    public const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    public const BODYLESS_METHODS = ['GET', 'DELETE'];

    public const BODY_TYPES = ['none', 'raw', 'form_data', 'form_urlencoded'];

    public const DEFAULT_RAW_CONTENT_TYPE = 'application/json';

    public const FORM_URLENCODED_CONTENT_TYPE = 'application/x-www-form-urlencoded';

    public const BLOCKED_HOSTNAMES = ['localhost', 'metadata.google.internal'];

    public const FILTER_OPERATORS = ['is_not_empty', 'is_empty', 'equals', 'not_equals', 'contains', 'not_contains', 'greater_than', 'less_than'];

    public const OPTIONS_VARIABLE_PREFIX = '__options_';

    public const OPTIONS_PAGE_VARIABLE_PREFIX = '__options_page_';

    /** 9 options plus the "View more" row fills the Cloud API's 10-row list cap. */
    public const OPTION_PAGE_SIZE = 9;

    public const VIEW_MORE_LABEL = 'View more';

    public const VIEW_MORE_VALUE = '__view_more';

    // ---- variable helpers ------------------------------------------------------------

    /** Case-insensitive lookup in a string map; null when absent. */
    public static function resolveCi(array $variables, string $key): ?string
    {
        if (array_key_exists($key, $variables)) {
            return self::str($variables[$key]);
        }
        $lower = strtolower($key);
        foreach ($variables as $k => $v) {
            if (strtolower((string) $k) === $lower) {
                return self::str($v);
            }
        }

        return null;
    }

    /** Replace `@variable` tokens (an `@` right after a word char is literal, e.g. emails). */
    public static function replaceSessionTokens(string $template, callable $resolve): string
    {
        return preg_replace_callback('/@([a-zA-Z_][a-zA-Z0-9_]*)/', function ($m) use ($template, $resolve) {
            $offset = $m[0][1];
            if ($offset > 0 && preg_match('/[a-zA-Z0-9_]/', $template[$offset - 1])) {
                return $m[0][0];
            }

            return $resolve($m[1][0]);
        }, $template, -1, $count, PREG_OFFSET_CAPTURE) ?? $template;
    }

    /** `{{x}}` reads contact attributes first then session variables; `@x` reads session variables only. */
    public static function renderTemplate(string $template, array $variables = [], array $contactAttributes = []): string
    {
        $result = preg_replace_callback('/\{\{([^}]+)\}\}/', function ($m) use ($variables, $contactAttributes) {
            $key = trim($m[1]);
            if ($key === 'user_name' || $key === 'patient_name') {
                return self::resolveCi($contactAttributes, $key)
                    ?? ($contactAttributes['name'] ?? null)
                    ?? self::resolveCi($variables, $key)
                    ?? self::resolveCi($variables, 'name')
                    ?? '';
            }

            return self::resolveCi($contactAttributes, $key) ?? self::resolveCi($variables, $key) ?? '';
        }, $template) ?? $template;

        return self::replaceSessionTokens($result, fn ($key) => self::resolveCi($variables, $key) ?? '');
    }

    /** `{{ name }}` / `@status` → `name` / `status`. */
    public static function normalizeVariableName(string $name): string
    {
        $trimmed = trim($name);
        if (preg_match('/^\{\{\s*([^}]+)\s*\}\}$/', $trimmed, $m)) {
            return trim($m[1]);
        }
        if (str_starts_with($trimmed, '@')) {
            return trim(substr($trimmed, 1));
        }

        return $trimmed;
    }

    // ---- JSON path -------------------------------------------------------------------

    /** Parse `a.b`, `a.0.b`, `a[0].b`, `a[*].b` into tokens. */
    private static function parsePath(string $path): array
    {
        $tokens = [];
        foreach (explode('.', $path) as $segment) {
            $trimmed = trim($segment);
            if ($trimmed === '') {
                continue;
            }
            $bracketAt = strpos($trimmed, '[');
            $name = trim($bracketAt === false ? $trimmed : substr($trimmed, 0, $bracketAt));
            if ($name !== '') {
                $tokens[] = ctype_digit($name) ? ['index', (int) $name] : ['key', $name];
            }
            if ($bracketAt === false) {
                continue;
            }
            preg_match_all('/\[([^\]]*)\]/', $trimmed, $all);
            foreach ($all[1] as $inner) {
                $inner = trim(trim($inner), '\'"');
                if ($inner === '*') {
                    $tokens[] = ['wildcard', null];
                } elseif ($inner !== '' && ctype_digit($inner)) {
                    $tokens[] = ['index', (int) $inner];
                } elseif ($inner !== '') {
                    $tokens[] = ['key', $inner];
                }
            }
        }

        return $tokens;
    }

    private static function readKey(array $obj, string $part): mixed
    {
        if (array_key_exists($part, $obj)) {
            return $obj[$part];
        }
        $lower = strtolower($part);
        foreach ($obj as $k => $v) {
            if (strtolower((string) $k) === $lower) {
                return $v;
            }
        }

        return null;
    }

    /** @return array{0: array, 1: bool} [values, fanned] */
    private static function walk(mixed $root, array $tokens): array
    {
        $current = [$root];
        $fanned = false;
        foreach ($tokens as [$kind, $arg]) {
            $next = [];
            foreach ($current as $val) {
                if ($kind === 'wildcard') {
                    $fanned = true;
                    if (is_array($val) && array_is_list($val)) {
                        array_push($next, ...$val);
                    }
                } elseif ($kind === 'index') {
                    if (is_array($val) && array_is_list($val) && array_key_exists($arg, $val)) {
                        $next[] = $val[$arg];
                    }
                } elseif (is_array($val) && ($val === [] || ! array_is_list($val))) {
                    $stepped = self::readKey($val, $arg);
                    if ($stepped !== null) {
                        $next[] = $stepped;
                    }
                }
            }
            $current = $next;
        }

        return [$current, $fanned];
    }

    private static function stringify(mixed $val): string
    {
        if ($val === null) {
            return '';
        }
        if (is_bool($val)) {
            return $val ? 'true' : 'false';
        }
        if (is_array($val)) {
            if (array_is_list($val)) {
                return implode(', ', array_values(array_filter(array_map([self::class, 'stringify'], $val), fn ($v) => $v !== '')));
            }

            return json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return (string) $val;
    }

    private static function str(mixed $v): string
    {
        return is_array($v) ? self::stringify($v) : (string) ($v ?? '');
    }

    private static function readPathValue(mixed $root, string $path): mixed
    {
        if (trim($path) === '') {
            return $root;
        }

        return self::walk($root, self::parsePath($path))[0][0] ?? null;
    }

    /** @return array{0: bool, 1: mixed} */
    private static function parseJson(string $text): array
    {
        $decoded = json_decode($text, true);

        return json_last_error() === JSON_ERROR_NONE ? [true, $decoded] : [false, null];
    }

    /** A value at a dot path of a JSON response, or the whole body when the path is empty. */
    public static function extractValue(string $responseText, string $responsePath): string
    {
        if (trim($responsePath) === '') {
            return $responseText;
        }
        [$ok, $parsed] = self::parseJson($responseText);
        if (! $ok) {
            return $responseText;
        }
        [$values, $fanned] = self::walk($parsed, self::parsePath($responsePath));
        if ($fanned) {
            return implode(', ', array_values(array_filter(array_map([self::class, 'stringify'], $values), fn ($v) => $v !== '')));
        }

        return self::stringify($values[0] ?? null);
    }

    private static function matchesFilter(mixed $item, array $filter): bool
    {
        $actual = self::stringify(self::readPathValue($item, (string) ($filter['field'] ?? '')));
        $expected = trim((string) ($filter['value'] ?? ''));

        return match ($filter['operator'] ?? null) {
            'is_empty' => trim($actual) === '',
            'is_not_empty' => trim($actual) !== '',
            'equals' => strtolower(trim($actual)) === strtolower($expected),
            'not_equals' => strtolower(trim($actual)) !== strtolower($expected),
            'contains' => str_contains(strtolower($actual), strtolower($expected)),
            'not_contains' => ! str_contains(strtolower($actual), strtolower($expected)),
            'greater_than', 'less_than' => is_numeric(trim($actual)) && is_numeric($expected)
                && ($filter['operator'] === 'greater_than' ? (float) trim($actual) > (float) $expected : (float) trim($actual) < (float) $expected),
            default => true,
        };
    }

    public static function isListMapping(array $mapping): bool
    {
        return ($mapping['kind'] ?? null) === 'list';
    }

    /** Pickable [{label, value}] rows for an option-list mapping (label and value read from the same item). */
    public static function extractOptionPairs(string $responseText, array $mapping): array
    {
        [$ok, $parsed] = self::parseJson($responseText);
        if (! $ok) {
            return [];
        }
        $arrayPath = trim((string) ($mapping['arrayPath'] ?? '')) ?: trim((string) ($mapping['responsePath'] ?? ''));
        [$values, $fanned] = self::walk($parsed, self::parsePath($arrayPath));
        $first = $values[0] ?? null;
        $items = $fanned ? $values : ((is_array($first) && array_is_list($first)) ? $first : $values);

        $filters = array_filter($mapping['filters'] ?? [], fn ($f) => ! empty($f['operator'])
            && (trim((string) ($f['field'] ?? '')) !== '' || in_array($f['operator'], ['is_empty', 'is_not_empty'], true)));

        $pairs = [];
        foreach ($items as $item) {
            foreach ($filters as $f) {
                if (! self::matchesFilter($item, $f)) {
                    continue 2;
                }
            }
            $value = trim(self::stringify(self::readPathValue($item, (string) ($mapping['valuePath'] ?? ''))));
            if ($value === '') {
                continue;
            }
            $labelPath = trim((string) ($mapping['labelPath'] ?? ''));
            $label = $labelPath !== '' ? trim(self::stringify(self::readPathValue($item, $labelPath))) : '';
            $pairs[] = ['label' => $label !== '' ? $label : $value, 'value' => $value];
        }

        return $pairs;
    }

    public static function optionsVariableKey(string $variableName): string
    {
        return self::OPTIONS_VARIABLE_PREFIX.strtolower(self::normalizeVariableName($variableName));
    }

    public static function optionsPageVariableKey(string $variableName): string
    {
        return self::OPTIONS_PAGE_VARIABLE_PREFIX.strtolower(self::normalizeVariableName($variableName));
    }

    public static function readOptionPairs(array $variables, string $variableName): array
    {
        $raw = self::resolveCi($variables, self::optionsVariableKey($variableName));
        if (! $raw) {
            return [];
        }
        [$ok, $parsed] = self::parseJson($raw);
        if (! $ok || ! is_array($parsed)) {
            return [];
        }

        return array_values(array_filter($parsed, fn ($p) => is_array($p) && is_string($p['label'] ?? null)
            && is_string($p['value'] ?? null) && $p['value'] !== ''));
    }

    // ---- request ---------------------------------------------------------------------

    private static function isPrivateIpv4(string $host): bool
    {
        $octets = explode('.', $host);
        if (count($octets) !== 4) {
            return false;
        }
        foreach ($octets as $o) {
            if (! preg_match('/^\d{1,3}$/', $o) || (int) $o > 255) {
                return false;
            }
        }
        [$a, $b] = [(int) $octets[0], (int) $octets[1]];

        return $a === 0 || $a === 127 || $a === 10 || ($a === 169 && $b === 254) || ($a === 172 && $b >= 16 && $b <= 31)
            || ($a === 192 && $b === 168) || ($a === 100 && $b >= 64 && $b <= 127) || $a >= 224;
    }

    private static function isPrivateIpv6(string $host): bool
    {
        $addr = strtolower(trim($host, '[]'));

        return $addr === '::1' || $addr === '::' || preg_match('/^f[cd]/', $addr) || preg_match('/^fe[89ab]/', $addr);
    }

    private static function parseUrl(string $rawUrl): array
    {
        $parts = parse_url($rawUrl);
        if ($rawUrl === '' || $parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            throw new WebhookRequestException('Invalid webhook URL: '.($rawUrl !== '' ? $rawUrl : '(empty)'));
        }
        if (! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            throw new WebhookRequestException('Webhook URL must start with http:// or https://.');
        }
        // Skipped locally so a developer can point a node at their own machine.
        if (! app()->isLocal()) {
            $host = strtolower($parts['host']);
            if (in_array($host, self::BLOCKED_HOSTNAMES, true) || str_ends_with($host, '.localhost')
                || self::isPrivateIpv4($host) || self::isPrivateIpv6($host)) {
                throw new WebhookRequestException("Webhook URL points to a private address ({$parts['host']}), which is not allowed.");
            }
        }

        return $parts;
    }

    private static function renderKeyValues(?array $pairs, array $variables, array $attrs): array
    {
        $out = [];
        foreach ($pairs ?? [] as $p) {
            $key = trim((string) ($p['key'] ?? ''));
            if ($key !== '') {
                $out[] = ['key' => $key, 'value' => self::renderTemplate((string) ($p['value'] ?? ''), $variables, $attrs)];
            }
        }

        return $out;
    }

    /** Nodes saved before body types existed carry only a template: missing type means raw when it has content. */
    public static function resolveBodyType(?string $bodyType, ?string $bodyTemplate): string
    {
        if (in_array($bodyType, self::BODY_TYPES, true)) {
            return $bodyType;
        }

        return trim((string) $bodyTemplate) !== '' ? 'raw' : 'none';
    }

    public static function resolveMethod(?string $method): string
    {
        $upper = strtoupper((string) $method);

        return in_array($upper, self::METHODS, true) ? $upper : 'POST';
    }

    /**
     * Build the request. Input keys: url, method, headers, query_params, body_type, body_template,
     * body_content_type, body_params, variables, contact_attributes.
     *
     * @return array{url: string, method: string, headers: array, body: mixed, body_type: string, content_type: ?string}
     */
    public static function build(array $input): array
    {
        $variables = $input['variables'] ?? [];
        $attrs = $input['contact_attributes'] ?? [];
        $method = self::resolveMethod($input['method'] ?? null);
        $url = self::renderTemplate((string) ($input['url'] ?? ''), $variables, $attrs);
        self::parseUrl($url);

        $query = self::renderKeyValues($input['query_params'] ?? null, $variables, $attrs);
        if ($query) {
            $qs = http_build_query(collect($query)->mapWithKeys(fn ($p) => [$p['key'] => $p['value']])->all());
            [$base, $fragment] = array_pad(explode('#', $url, 2), 2, null);
            $url = $base.(str_contains($base, '?') ? '&' : '?').$qs.($fragment !== null ? '#'.$fragment : '');
        }

        $bodyType = in_array($method, self::BODYLESS_METHODS, true)
            ? 'none'
            : self::resolveBodyType($input['body_type'] ?? null, $input['body_template'] ?? null);

        $body = null;
        $contentType = null;
        if ($bodyType === 'raw') {
            $raw = self::renderTemplate((string) ($input['body_template'] ?? ''), $variables, $attrs);
            if ($raw !== '') {
                $body = $raw;
                $contentType = trim((string) ($input['body_content_type'] ?? '')) ?: self::DEFAULT_RAW_CONTENT_TYPE;
            }
        } elseif ($bodyType === 'form_urlencoded') {
            $pairs = self::renderKeyValues($input['body_params'] ?? null, $variables, $attrs);
            $encoded = implode('&', array_map(fn ($p) => rawurlencode($p['key']).'='.rawurlencode($p['value']), $pairs));
            if ($encoded !== '') {
                $body = $encoded;
                $contentType = self::FORM_URLENCODED_CONTENT_TYPE;
            }
        } elseif ($bodyType === 'form_data') {
            $pairs = self::renderKeyValues($input['body_params'] ?? null, $variables, $attrs);
            if ($pairs) {
                $body = array_map(fn ($p) => ['name' => $p['key'], 'contents' => $p['value']], $pairs);
            }
        }

        $headers = [];
        if ($contentType) {
            $headers['Content-Type'] = $contentType;
        }
        // User headers land last so an explicit Content-Type overrides the derived one.
        foreach (self::renderKeyValues($input['headers'] ?? null, $variables, $attrs) as $h) {
            foreach (array_keys($headers) as $existing) {
                if (strcasecmp($existing, $h['key']) === 0) {
                    unset($headers[$existing]);
                }
            }
            $headers[$h['key']] = $h['value'];
        }

        return ['url' => $url, 'method' => $method, 'headers' => $headers, 'body' => $body, 'body_type' => $bodyType, 'content_type' => $contentType];
    }

    /**
     * Build and send the request (15s timeout). Throws WebhookRequestException for a refused URL
     * and lets connection errors propagate.
     *
     * @return array{url: string, method: string, headers: array, body_type: string, response: Response, response_text: string}
     */
    public static function execute(array $input): array
    {
        $built = self::build($input);

        $request = Http::timeout(self::TIMEOUT_SECONDS)->connectTimeout(10);
        $options = [];
        if (is_array($built['body'])) {
            $request = $request->asMultipart();
            $options['multipart'] = $built['body'];
        } elseif ($built['body'] !== null) {
            $options['body'] = $built['body'];
        }
        $request = $request->withHeaders($built['headers']);

        $response = $request->send($built['method'], $built['url'], $options);
        $text = substr((string) $response->body(), 0, self::MAX_RESPONSE_BYTES);

        return [
            'url' => $built['url'], 'method' => $built['method'], 'headers' => $built['headers'],
            'body_type' => $built['body_type'], 'response' => $response, 'response_text' => $text,
        ];
    }

    public static function inferTargetType(string $variableName, ?string $targetType = null): string
    {
        if (in_array($targetType, ['custom_attribute', 'variable'], true)) {
            return $targetType;
        }

        return str_starts_with(trim($variableName), '@') ? 'variable' : 'custom_attribute';
    }

    /**
     * Split response mappings into session variables vs contact attribute updates.
     *
     * @return array{0: array, 1: array<int, array{key: string, value: string}>}
     */
    public static function processMappings(string $responseText, array $mappings, array $currentVars): array
    {
        $vars = $currentVars;
        $attrs = [];
        foreach ($mappings as $rv) {
            $key = self::normalizeVariableName((string) ($rv['variableName'] ?? ''));
            if ($key === '') {
                continue;
            }
            if (self::isListMapping($rv)) {
                $vars[self::optionsVariableKey($key)] = json_encode(self::extractOptionPairs($responseText, $rv), JSON_UNESCAPED_UNICODE);
                $vars[self::optionsPageVariableKey($key)] = '0';
                self::setWithAlias($vars, $key, '');

                continue;
            }
            $value = self::extractValue($responseText, (string) ($rv['responsePath'] ?? ''));
            if (self::inferTargetType((string) ($rv['variableName'] ?? ''), $rv['targetType'] ?? null) === 'custom_attribute') {
                $attrs[] = ['key' => $key, 'value' => $value];
            } else {
                self::setWithAlias($vars, $key, $value);
            }
        }

        return [$vars, $attrs];
    }

    private static function setWithAlias(array &$vars, string $key, string $value): void
    {
        $vars[$key] = $value;
        if (strtolower($key) !== $key) {
            $vars[strtolower($key)] = $value;
        }
    }

    /** One page of an option list, with a "View more" row when more remain. */
    public static function optionPage(array $all, int $page): array
    {
        $needsPaging = count($all) > self::OPTION_PAGE_SIZE + 1;
        $start = $needsPaging ? max($page, 0) * self::OPTION_PAGE_SIZE : 0;
        $slice = $needsPaging ? array_slice($all, $start, self::OPTION_PAGE_SIZE) : $all;
        if ($needsPaging && $start + self::OPTION_PAGE_SIZE < count($all)) {
            $slice[] = ['label' => self::VIEW_MORE_LABEL, 'value' => self::VIEW_MORE_VALUE];
        }

        return array_values($slice);
    }

    /** Resolve the picked option: the echoed `opt_N` reply id first, then label, then value. */
    public static function pickedOption(array $options, string $messageBody, ?string $replyOptionId): ?array
    {
        if ($replyOptionId && preg_match('/^opt_(\d+)$/', $replyOptionId, $m) && isset($options[(int) $m[1] - 1])) {
            return $options[(int) $m[1] - 1];
        }
        $normalized = strtolower(trim($messageBody));
        if ($normalized === '') {
            return null;
        }
        foreach (['label', 'value'] as $field) {
            foreach ($options as $o) {
                if (strtolower(trim((string) $o[$field])) === $normalized) {
                    return $o;
                }
            }
        }

        return null;
    }

    public static function isViewMore(?array $option): bool
    {
        return ($option['value'] ?? null) === self::VIEW_MORE_VALUE;
    }
}
