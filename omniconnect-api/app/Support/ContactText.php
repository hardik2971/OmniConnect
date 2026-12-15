<?php

namespace App\Support;

use App\Models\Contact;

/**
 * Text written once for many people: `{Hi|Hello}` picks one wording per person, and
 * `{{contact.name}}`, `{{contact.first_name}}`, `{{contact.phone}}`, `{{contact.email}}`,
 * `{{contact.attributes.<key>}}` are filled in. Pick wordings before filling, so a contact's
 * own data can never add options.
 */
class ContactText
{
    private const TOKEN = '/\{\{\s*contact\.([a-zA-Z0-9_.\- ]+?)\s*\}\}/';

    /** One `{…}` group; an option may hold a {{token}}, but not another group. */
    private const GROUP = '/(?<!\{)\{((?:\{\{[^{}]*\}\}|[^{}])*)\}(?!\})/u';

    private const FIELDS = ['name', 'first_name', 'phone', 'email'];

    /** The same seed always gives the same wording, so a retry repeats the first attempt. */
    public static function vary(string $text, string $seed): string
    {
        $n = 0;

        return (string) preg_replace_callback(self::GROUP, function ($m) use ($seed, &$n) {
            if (! str_contains($m[1], '|')) {
                return $m[0]; // ordinary braces
            }
            $options = explode('|', $m[1]);

            return $options[crc32($seed.':'.$n++) % count($options)];
        }, $text);
    }

    public static function fill(string $text, Contact $contact): string
    {
        if (! str_contains($text, '{{')) {
            return $text;
        }

        return (string) preg_replace_callback(self::TOKEN, function ($m) use ($contact) {
            $v = str_starts_with($m[1], 'attributes.')
                ? data_get($contact->attributes ?? [], substr($m[1], 11))
                : match ($m[1]) {
                    'name' => $contact->name,
                    'first_name' => explode(' ', trim((string) $contact->name))[0] ?? '',
                    'phone' => $contact->wa_id,
                    'email' => $contact->email,
                    default => null,
                };

            return is_scalar($v) ? (string) $v : '';
        }, $text);
    }

    /** What would go out wrong with this text, in plain words; null when it is fine. */
    public static function problem(string $text): ?string
    {
        preg_match_all('/\{\{([^{}]*)\}\}/', $text, $tokens);
        foreach ($tokens[1] as $token) {
            $field = preg_match('/^\s*contact\.(.+?)\s*$/', $token, $m) ? $m[1] : '';
            if (! in_array($field, self::FIELDS, true) && ! preg_match('/^attributes\.[a-zA-Z0-9_.\- ]+$/', $field)) {
                return 'There is no contact field called {{'.trim($token).'}}.';
            }
        }
        $rest = (string) preg_replace(['/\{\{[^{}]*\}\}/', '/\{[^{}]*\}/'], '', $text);

        return preg_match('/[{}]/', $rest) ? 'A { or } has no partner. Write wordings to choose from like {Hi|Hello}.' : null;
    }
}
