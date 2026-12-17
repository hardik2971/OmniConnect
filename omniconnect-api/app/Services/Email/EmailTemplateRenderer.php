<?php

namespace App\Services\Email;

use App\Models\Business;
use App\Models\Contact;
use App\Models\EmailTemplate;
use Illuminate\Validation\ValidationException;

/**
 * Turns the blocks of an email template into email-safe HTML (tables and inline styles, 600px wide, no CSS that mail
 * programs drop) and a plain-text copy, filling in merge tags such as {{first_name}}.
 * Used by the inbox ("insert template"), the test send, and open for campaigns: renderFor($template, $contact).
 */
class EmailTemplateRenderer
{
    public const TYPES = ['title', 'text', 'image', 'button', 'divider', 'footer'];

    public const MAX_BLOCKS = 40;

    /** Merge tags and what they become. */
    public const TAGS = [
        'name' => 'Full name of the contact',
        'first_name' => 'First name',
        'last_name' => 'Last name',
        'email' => 'Email address',
        'phone' => 'Phone number',
        'business_name' => 'Your business name',
    ];

    /** @return array{subject: string, html: string, text: string} */
    public function renderFor(EmailTemplate $template, ?Contact $contact, ?Business $business = null): array
    {
        return $this->render((string) $template->subject, (array) $template->blocks, self::values($contact, $business));
    }

    /** @return array<string, string> */
    public static function values(?Contact $contact, ?Business $business): array
    {
        $name = trim((string) $contact?->name);
        $parts = preg_split('/\s+/', $name, 2) ?: [''];

        return [
            'name' => $name, 'first_name' => $parts[0] ?? '', 'last_name' => $parts[1] ?? '',
            'email' => (string) $contact?->email, 'phone' => $contact?->wa_id ? '+'.$contact->wa_id : '',
            'business_name' => (string) $business?->name,
        ];
    }

    /** Values shown in the editor preview. */
    public static function sample(?Business $business): array
    {
        return ['name' => 'Asha Patel', 'first_name' => 'Asha', 'last_name' => 'Patel', 'email' => 'asha@example.com',
            'phone' => '+919876543210', 'business_name' => (string) ($business?->name ?: 'Your business')];
    }

    /** @return array{subject: string, html: string, text: string} */
    public function render(string $subject, array $blocks, array $values): array
    {
        $fill = fn (string $s) => self::fill($s, $values);
        $rows = [];
        $text = [];
        foreach ($blocks as $b) {
            switch ($b['type'] ?? null) {
                case 'title':
                    $t = $fill((string) ($b['text'] ?? ''));
                    $rows[] = '<tr><td style="padding:8px 32px 4px;font-family:Arial,Helvetica,sans-serif;font-size:24px;line-height:1.3;font-weight:bold;color:#111827">'.self::lines($t).'</td></tr>';
                    $text[] = $t;
                    break;
                case 'text':
                    $t = $fill((string) ($b['text'] ?? ''));
                    $rows[] = '<tr><td style="padding:8px 32px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.6;color:#374151">'.self::lines($t).'</td></tr>';
                    $text[] = $t;
                    break;
                case 'image':
                    $img = '<img src="'.e((string) $b['url']).'" alt="'.e($fill((string) ($b['alt'] ?? ''))).'" width="536" style="display:block;width:100%;max-width:536px;height:auto;border:0;border-radius:8px">';
                    if (! empty($b['link'])) {
                        $img = '<a href="'.e(self::safeUrl($fill((string) $b['link']))).'" target="_blank">'.$img.'</a>';
                    }
                    $rows[] = '<tr><td style="padding:8px 32px">'.$img.'</td></tr>';
                    break;
                case 'button':
                    $label = $fill((string) ($b['label'] ?? ''));
                    $url = self::safeUrl($fill((string) ($b['url'] ?? '')));
                    $rows[] = '<tr><td style="padding:12px 32px"><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>'
                        .'<td style="border-radius:8px;background:#111827"><a href="'.e($url).'" target="_blank" style="display:inline-block;padding:12px 24px;'
                        .'font-family:Arial,Helvetica,sans-serif;font-size:15px;font-weight:bold;color:#ffffff;text-decoration:none;border-radius:8px">'.e($label).'</a>'
                        .'</td></tr></table></td></tr>';
                    $text[] = $label.': '.$url;
                    break;
                case 'divider':
                    $rows[] = '<tr><td style="padding:12px 32px"><hr style="border:0;border-top:1px solid #e5e7eb;margin:0"></td></tr>';
                    $text[] = '---';
                    break;
                case 'footer':
                    $t = $fill((string) ($b['text'] ?? ''));
                    $rows[] = '<tr><td style="padding:16px 32px 8px;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.5;color:#6b7280">'.self::lines($t).'</td></tr>';
                    $text[] = $t;
                    break;
            }
        }
        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
            .'<body style="margin:0;padding:0;background:#f3f4f6">'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f3f4f6"><tr><td align="center" style="padding:24px 12px">'
            .'<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background:#ffffff;border-radius:12px">'
            .'<tr><td style="height:16px"></td></tr>'.implode('', $rows).'<tr><td style="height:24px"></td></tr>'
            .'</table></td></tr></table></body></html>';

        return ['subject' => mb_substr(trim(preg_replace('/\s+/', ' ', $fill($subject))), 0, 255), 'html' => $html, 'text' => trim(implode("\n\n", array_filter($text, fn ($t) => trim($t) !== '')))];
    }

    /** {{ first_name }} → the value; an unknown tag becomes empty. */
    public static function fill(string $s, array $values): string
    {
        return preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/i', fn ($m) => (string) ($values[strtolower($m[1])] ?? ''), $s);
    }

    /** A filled-in link that is not http(s) (a merge tag can hold anything) becomes "#". */
    private static function safeUrl(string $url): string
    {
        return preg_match('#^(https?:|mailto:)#i', trim($url)) ? trim($url) : '#';
    }

    private static function lines(string $s): string
    {
        return nl2br(e($s), false);
    }

    /**
     * Checks and tidies blocks from the editor.
     *
     * @throws ValidationException
     */
    public static function clean(mixed $blocks): array
    {
        if (! is_array($blocks) || ! $blocks) {
            throw ValidationException::withMessages(['blocks' => 'Add at least one block.']);
        }
        if (count($blocks) > self::MAX_BLOCKS) {
            throw ValidationException::withMessages(['blocks' => 'A template can have at most '.self::MAX_BLOCKS.' blocks.']);
        }
        $out = [];
        $link = fn ($v) => is_string($v) && (preg_match('#^https?://\S+$#i', trim($v)) || preg_match('/^\{\{\s*[a-z_]+\s*\}\}/i', trim($v)));
        foreach (array_values($blocks) as $i => $b) {
            $type = is_array($b) ? ($b['type'] ?? null) : null;
            $err = fn (string $field, string $msg) => throw ValidationException::withMessages(["blocks.$i.$field" => $msg]);
            $str = fn (string $k, int $max) => mb_substr(trim((string) (is_scalar($b[$k] ?? null) ? $b[$k] : '')), 0, $max);
            switch ($type) {
                case 'title':
                case 'text':
                case 'footer':
                    $t = $str('text', $type === 'title' ? 300 : 5000);
                    if ($t === '') {
                        $err('text', 'Write some text or remove this block.');
                    }
                    $out[] = ['type' => $type, 'text' => $t];
                    break;
                case 'image':
                    $url = $str('url', 1000);
                    if (! preg_match('#^https://\S+$#i', $url)) {
                        $err('url', 'The picture needs a public https link.');
                    }
                    $l = $str('link', 1000);
                    if ($l !== '' && ! $link($l)) {
                        $err('link', 'The link must start with http:// or https://.');
                    }
                    $out[] = array_filter(['type' => 'image', 'url' => $url, 'alt' => $str('alt', 200), 'link' => $l]);
                    break;
                case 'button':
                    $label = $str('label', 60);
                    $url = $str('url', 1000);
                    if ($label === '') {
                        $err('label', 'Give the button a label.');
                    }
                    if (! $link($url)) {
                        $err('url', 'The button link must start with http:// or https://.');
                    }
                    $out[] = ['type' => 'button', 'label' => $label, 'url' => $url];
                    break;
                case 'divider':
                    $out[] = ['type' => 'divider'];
                    break;
                default:
                    $err('type', 'Unknown block.');
            }
        }

        return $out;
    }
}
