<?php

namespace App\Services\WhatsAppFlows;

/**
 * Converts an in-app WhatsApp flow (name + screens + fields) into a Meta "Flow JSON" document for an
 * endpoint-less (static) flow — the form collects answers and the terminal screen `complete`s, returning
 * them in the nfm_reply webhook — and back (best-effort) for flows synced from Meta.
 *
 * Field mapping: short-answer → TextInput, paragraph → TextArea, dropdown → Dropdown,
 * single-choice → RadioButtonsGroup, multi-choice → CheckboxGroup, opt-in → OptIn, date → DatePicker,
 * large-heading → TextHeading, small-text → TextCaption. WhatsApp has no star component, so rating becomes a
 * RadioButtonsGroup with five fixed options. A screen's subtitle is a TextSubheading before its fields.
 * Multi-screen flows thread collected values forward via each screen's `data` and the navigate/complete
 * action payloads.
 *
 * Screens/fields use the API's snake_case shape:
 *   ['title' => …, 'subtitle'? => …, 'button_label' => …, 'fields' => [['type', 'label', 'required', 'supporting_text'?, 'options'?]]]
 */
class FlowJsonBuilder
{
    /**
     * Storage guard only (mirrors the 255 max in validation). Meta's per-component label limits are a
     * rendering budget, not validation — verified against the Flow API — so they're deliberately not applied.
     */
    public const TEXT_MAX_LENGTH = 255;

    public const META_CATEGORIES = [
        'SIGN_UP', 'SIGN_IN', 'APPOINTMENT_BOOKING', 'LEAD_GENERATION', 'CONTACT_US', 'CUSTOMER_SUPPORT', 'SURVEY', 'OTHER',
    ];

    public const DISPLAY_TYPES = ['large-heading', 'small-text'];

    public static function version(): string
    {
        return (string) (config('services.meta.flow_json_version') ?: '7.3');
    }

    /** Readable label for a Meta flow category; `mapCategory(categoryLabel($c)) === $c` round-trips. */
    public static function categoryLabel(?string $category): string
    {
        return match ($category) {
            'SIGN_UP' => 'Sign up',
            'SIGN_IN' => 'Sign in',
            'APPOINTMENT_BOOKING' => 'Appointment Booking',
            'LEAD_GENERATION' => 'Lead Generation',
            'CONTACT_US' => 'Contact us',
            'CUSTOMER_SUPPORT' => 'Customer support',
            'SURVEY' => 'Survey',
            default => 'Other',
        };
    }

    /** Map a free-text category onto Meta's fixed flow categories. */
    public static function mapCategory(?string $category): string
    {
        $c = strtolower((string) $category);
        if (in_array(strtoupper($c), self::META_CATEGORIES, true)) {
            return strtoupper($c);
        }

        return match (true) {
            str_contains($c, 'lead') => 'LEAD_GENERATION',
            str_contains($c, 'appointment') || str_contains($c, 'booking') => 'APPOINTMENT_BOOKING',
            str_contains($c, 'survey') || str_contains($c, 'feedback') => 'SURVEY',
            str_contains($c, 'sign up') || str_contains($c, 'signup') => 'SIGN_UP',
            str_contains($c, 'sign in') || str_contains($c, 'signin') || str_contains($c, 'login') => 'SIGN_IN',
            str_contains($c, 'contact') => 'CONTACT_US',
            str_contains($c, 'support') => 'CUSTOMER_SUPPORT',
            default => 'OTHER',
        };
    }

    public static function isDisplayType(?string $type): bool
    {
        return in_array($type, self::DISPLAY_TYPES, true);
    }

    private static function slugify(?string $input): string
    {
        $s = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(trim((string) $input))), '_');

        return $s !== '' ? $s : 'field';
    }

    private static function cap(?string $value): string
    {
        return mb_substr((string) $value, 0, self::TEXT_MAX_LENGTH);
    }

    /** Flow slug prefixing every derived attribute (always starts with a letter). */
    public static function flowSlug(string $flowName): string
    {
        $base = self::slugify($flowName);

        return preg_match('/^[a-z]/', $base) ? $base : 'flow_'.$base;
    }

    /**
     * Stable custom-attribute name per input field, in order. These double as the Meta form component
     * `name`s, so an nfm_reply's keys map 1:1 to variables.
     *
     * @param  string[]  $labels
     * @return string[]
     */
    public static function deriveFieldAttributes(string $flowName, array $labels): array
    {
        $base = self::flowSlug($flowName);
        $seen = [];
        $out = [];
        foreach ($labels as $label) {
            $attr = $base.'_'.self::slugify($label);
            $n = $seen[$attr] ?? 0;
            $seen[$attr] = $n + 1;
            $out[] = $n > 0 ? $attr.'_'.($n + 1) : $attr;
        }

        return $out;
    }

    /** Attribute holding the whole flow submission. */
    public static function contentAttribute(string $flowName): string
    {
        return self::flowSlug($flowName).'_flow_content';
    }

    /** Letters-only sequence (A … Z, AA, …) — Meta screen ids forbid digits. */
    private static function letters(int $index): string
    {
        $n = $index;
        $s = '';
        do {
            $s = chr(65 + ($n % 26)).$s;
            $n = intdiv($n, 26) - 1;
        } while ($n >= 0);

        return $s;
    }

    public static function screenId(int $index): string
    {
        return 'SCREEN_'.self::letters($index);
    }

    /** Entry screen id of every flow this builder produces. */
    public static function firstScreenId(): string
    {
        return self::screenId(0);
    }

    private static function fieldComponent(array $field, string $name): array
    {
        $label = self::cap($field['label'] ?? '');
        $required = (bool) ($field['required'] ?? false);
        $guidance = trim((string) ($field['supporting_text'] ?? ''));
        $helper = $guidance !== '' ? ['helper-text' => self::cap($guidance)] : [];
        $description = $guidance !== '' ? ['description' => self::cap($guidance)] : [];
        $textInput = ['type' => 'TextInput', 'name' => $name, 'label' => $label, 'required' => $required, 'input-type' => 'text'] + $helper;

        switch ($field['type'] ?? 'short-answer') {
            case 'paragraph':
                return ['type' => 'TextArea', 'name' => $name, 'label' => $label, 'required' => $required] + $helper;
            case 'rating':
                return [
                    'type' => 'RadioButtonsGroup', 'name' => $name, 'label' => $label, 'required' => $required,
                    'data-source' => self::ratingOptions(),
                ] + $description;
            case 'dropdown':
            case 'single-choice':
            case 'multi-choice':
                $options = array_values(array_filter((array) ($field['options'] ?? []), fn ($o) => is_string($o) && trim($o) !== ''));
                // Meta requires a non-empty data-source; fall back to a text input otherwise.
                if (! $options) {
                    return $textInput;
                }

                if ($field['type'] === 'dropdown') {
                    // A Dropdown has neither `description` nor `helper-text`.
                    $description = [];
                }

                return [
                    'type' => ['multi-choice' => 'CheckboxGroup', 'dropdown' => 'Dropdown'][$field['type']] ?? 'RadioButtonsGroup',
                    'name' => $name,
                    'label' => $label,
                    'required' => $required,
                    'data-source' => array_map(fn ($o) => ['id' => $o, 'title' => self::cap($o)], $options),
                ] + $description;
            case 'opt-in':
                return ['type' => 'OptIn', 'name' => $name, 'label' => $label, 'required' => $required];
            case 'date':
                return ['type' => 'DatePicker', 'name' => $name, 'label' => $label, 'required' => $required] + $helper;
            default:
                return $textInput;
        }
    }

    /** Five stars down to one; the ids ("5" … "1") are what comes back as the answer. */
    private static function ratingOptions(): array
    {
        return array_map(fn (int $n) => ['id' => (string) $n, 'title' => str_repeat('★', $n).str_repeat('☆', 5 - $n)], [5, 4, 3, 2, 1]);
    }

    /** How a screen declares an answer carried over from an earlier screen: the component's value type. */
    private static function carriedType(array $component): array
    {
        return match ($component['type']) {
            'CheckboxGroup' => ['type' => 'array', 'items' => ['type' => 'string'], '__example__' => []],
            'OptIn' => ['type' => 'boolean', '__example__' => false],
            default => ['type' => 'string', '__example__' => ''],
        };
    }

    /**
     * What stops a form from being published, in plain words; empty when it is ready.
     *
     * @return string[]
     */
    public static function problems(array $screens): array
    {
        $problems = [];
        $questions = 0;
        foreach (array_values($screens) as $si => $screen) {
            foreach (array_values($screen['fields'] ?? []) as $fi => $field) {
                $at = 'Screen '.($si + 1).', item '.($fi + 1).': ';
                $type = $field['type'] ?? null;
                if (trim((string) ($field['label'] ?? '')) === '') {
                    $problems[] = $at.(self::isDisplayType($type) ? 'write the text.' : 'write the question.');
                }
                if (self::isDisplayType($type)) {
                    continue;
                }
                $questions++;
                if (in_array($type, ['dropdown', 'single-choice', 'multi-choice'], true)) {
                    $options = array_map(fn ($o) => mb_strtolower(trim((string) $o)), array_values((array) ($field['options'] ?? [])));
                    if (! $options || in_array('', $options, true)) {
                        $problems[] = $at.(array_filter($options, fn ($o) => $o !== '') ? 'fill in or remove the empty option.' : 'add at least one option.');
                    } elseif (count(array_unique($options)) !== count($options)) {
                        $problems[] = $at.'two options are the same.';
                    }
                }
            }
        }

        return $questions ? $problems : ['Add at least one question.', ...$problems];
    }

    /** Builds the complete Meta Flow JSON for a flow. */
    public static function build(string $name, array $screens): array
    {
        if (! $screens) {
            $screens = [['title' => $name, 'button_label' => 'Submit', 'fields' => []]];
        }

        $labels = [];
        foreach ($screens as $s) {
            foreach ($s['fields'] ?? [] as $f) {
                if (! self::isDisplayType($f['type'] ?? null)) {
                    $labels[] = (string) ($f['label'] ?? '');
                }
            }
        }
        $attributes = self::deriveFieldAttributes($name, $labels);
        $attrIndex = 0;
        $accumulated = [];
        $out = [];
        $last = count($screens) - 1;

        foreach (array_values($screens) as $si => $screen) {
            $terminal = $si === $last;
            $children = [];
            $inputs = [];
            if (($subtitle = trim((string) ($screen['subtitle'] ?? ''))) !== '') {
                $children[] = ['type' => 'TextSubheading', 'text' => self::cap($subtitle)];
            }
            foreach ($screen['fields'] ?? [] as $field) {
                if (self::isDisplayType($field['type'] ?? null)) {
                    $text = self::cap(($field['label'] ?? '') !== '' ? $field['label'] : ' ');
                    $children[] = ($field['type'] === 'small-text') ? ['type' => 'TextCaption', 'text' => $text] : ['type' => 'TextHeading', 'text' => $text];

                    continue;
                }
                $attr = $attributes[$attrIndex++];
                $component = self::fieldComponent($field, $attr);
                $children[] = $component;
                $inputs[$attr] = self::carriedType($component);
            }

            $payload = [];
            foreach (array_keys($accumulated) as $n) {
                $payload[$n] = '${data.'.$n.'}';
            }
            foreach (array_keys($inputs) as $n) {
                $payload[$n] = '${form.'.$n.'}';
            }
            $action = $terminal
                ? ['name' => 'complete', 'payload' => (object) $payload]
                : ['name' => 'navigate', 'next' => ['type' => 'screen', 'name' => self::screenId($si + 1)], 'payload' => (object) $payload];

            $buttonLabel = (string) ($screen['button_label'] ?? '');
            $children[] = [
                'type' => 'Footer',
                'label' => self::cap($buttonLabel !== '' ? $buttonLabel : ($terminal ? 'Submit' : 'Continue')),
                'on-click-action' => $action,
            ];

            $title = (string) ($screen['title'] ?? '');
            $metaScreen = [
                'id' => self::screenId($si),
                'title' => self::cap($title !== '' ? $title : $name),
                'data' => (object) $accumulated,
                'layout' => [
                    'type' => 'SingleColumnLayout',
                    'children' => [['type' => 'Form', 'name' => 'flow_form', 'children' => $children]],
                ],
            ];
            if ($terminal) {
                $metaScreen['terminal'] = true;
            }
            $out[] = $metaScreen;
            $accumulated += $inputs;
        }

        return ['version' => self::version(), 'screens' => $out];
    }

    // ─── Flow JSON → builder screens (inverse mapping, for sync-from-Meta / hand-edited JSON) ───

    /** Entry screen id of a Flow JSON document (Meta opens the first screen in the array). */
    public static function firstScreenIdFrom(?array $flowJson): ?string
    {
        $first = $flowJson['screens'][0] ?? null;
        $id = is_array($first) ? ($first['id'] ?? null) : null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    private static function optionsFrom(mixed $source): array
    {
        if (! is_array($source)) {
            return [];
        }
        $out = [];
        foreach ($source as $item) {
            $title = is_array($item) ? (string) ($item['title'] ?? $item['id'] ?? '') : '';
            if (trim($title) !== '') {
                $out[] = self::cap($title);
            }
        }

        return $out;
    }

    private static function fieldFrom(array $c): ?array
    {
        $label = self::cap((string) (is_scalar($c['label'] ?? null) ? $c['label'] : (is_scalar($c['text'] ?? null) ? $c['text'] : '')));
        // `required` may be a `${data…}` binding — only trust a literal true.
        $required = ($c['required'] ?? null) === true;
        $guidance = null;
        foreach (['helper-text', 'description'] as $k) {
            if (is_string($c[$k] ?? null) && trim($c[$k]) !== '') {
                $guidance = $c[$k];
                break;
            }
        }
        $extra = $guidance !== null ? ['supporting_text' => self::cap($guidance)] : [];

        switch ($c['type'] ?? null) {
            case 'TextHeading':
            case 'TextSubheading':
                return ['type' => 'large-heading', 'label' => $label, 'required' => false];
            case 'TextCaption':
            case 'TextBody':
                return ['type' => 'small-text', 'label' => $label, 'required' => false];
            case 'OptIn':
                return ['type' => 'opt-in', 'label' => $label, 'required' => $required];
            case 'DatePicker':
                return ['type' => 'date', 'label' => $label, 'required' => $required] + $extra;
            case 'TextInput':
                return ['type' => 'short-answer', 'label' => $label, 'required' => $required] + $extra;
            case 'TextArea':
                return ['type' => 'paragraph', 'label' => $label, 'required' => $required] + $extra;
            case 'RadioButtonsGroup':
            case 'Dropdown':
            case 'CheckboxGroup':
            case 'ChipsSelector':
                $options = self::optionsFrom($c['data-source'] ?? null);
                if (! $options) {
                    return ['type' => 'short-answer', 'label' => $label, 'required' => $required] + $extra;
                }
                if ($c['type'] === 'RadioButtonsGroup' && ($c['data-source'] ?? null) === self::ratingOptions()) {
                    return ['type' => 'rating', 'label' => $label, 'required' => $required] + $extra;
                }
                $type = match ($c['type']) {
                    'CheckboxGroup', 'ChipsSelector' => 'multi-choice',
                    'Dropdown' => 'dropdown',
                    default => 'single-choice',
                };

                return ['type' => $type, 'label' => $label, 'required' => $required, 'options' => $options] + $extra;
            default:
                // Components the builder can't represent are skipped — only the in-app preview is partial.
                return null;
        }
    }

    private static function flatten(mixed $children): array
    {
        if (! is_array($children)) {
            return [];
        }
        $out = [];
        foreach ($children as $child) {
            if (! is_array($child)) {
                continue;
            }
            if (($child['type'] ?? null) === 'Form') {
                array_push($out, ...self::flatten($child['children'] ?? []));
            } else {
                $out[] = $child;
            }
        }

        return $out;
    }

    /** Best-effort inverse of build(): flows we built round-trip exactly; foreign flows keep representable fields. */
    public static function parseScreens(?array $flowJson): array
    {
        $screens = is_array($flowJson['screens'] ?? null) ? $flowJson['screens'] : [];
        $out = [];
        foreach ($screens as $screen) {
            if (! is_array($screen)) {
                continue;
            }
            $components = self::flatten($screen['layout']['children'] ?? []);
            $footer = null;
            $fields = [];
            $subtitle = null;
            if (($components[0]['type'] ?? null) === 'TextSubheading' && is_string($components[0]['text'] ?? null)) {
                $subtitle = self::cap(array_shift($components)['text']);
            }
            foreach ($components as $c) {
                if (($c['type'] ?? null) === 'Footer') {
                    $footer ??= $c;

                    continue;
                }
                if ($f = self::fieldFrom($c)) {
                    $fields[] = $f;
                }
            }
            $out[] = [
                'title' => self::cap(is_scalar($screen['title'] ?? null) ? (string) $screen['title'] : ''),
                'subtitle' => $subtitle,
                'button_label' => self::cap(is_scalar($footer['label'] ?? null) ? (string) $footer['label'] : 'Submit'),
                'fields' => $fields,
            ];
        }

        return $out;
    }
}
