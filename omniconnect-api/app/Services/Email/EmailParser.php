<?php

namespace App\Services\Email;

use Illuminate\Support\Carbon;
use Webklex\PHPIMAP\Config;
use Webklex\PHPIMAP\Message as ImapMessage;

/**
 * Reads one raw email (RFC 5322): headers, plain text, HTML and attachments.
 * The MIME body is taken apart by webklex/php-imap offline (no server involved); headers are decoded with iconv.
 */
class EmailParser
{
    public const MAX_ATTACHMENTS = 10;

    /**
     * @return array{message_id: string, in_reply_to: ?string, references: string[], subject: string,
     *   from: array{email: string, name: ?string}, to: string[], cc: string[], date: ?Carbon, text: string, html: ?string,
     *   attachments: array<int, array{name: string, mime: string, content: string}>, automated: ?string, bounce: bool, bounced_ids: string[]}
     */
    public function parse(string $raw): array
    {
        $raw = str_contains($raw, "\r\n") ? $raw : str_replace("\n", "\r\n", $raw);
        $split = strpos($raw, "\r\n\r\n");
        $head = $split === false ? $raw : substr($raw, 0, $split);
        $h = $this->headers($head);

        $text = '';
        $html = null;
        $attachments = [];
        try {
            $m = ImapMessage::fromString($raw, Config::make(['decoding' => ['options' => ['header' => 'mimeheader', 'message' => 'mimeheader', 'attachment' => 'mimeheader']]]));
            $text = $m->hasTextBody() ? (string) $m->getTextBody() : '';
            $html = $m->hasHTMLBody() ? (string) $m->getHTMLBody() : null;
            foreach ($m->getAttachments() as $a) {
                if (count($attachments) >= self::MAX_ATTACHMENTS) {
                    break;
                }
                $content = (string) $a->getContent();
                $mime = strtolower((string) ($a->getMimeType() ?: $a->content_type ?: 'application/octet-stream'));
                // A picture shown inside the HTML (cid:) is part of the layout, not a file the customer sent.
                $inline = strtolower((string) $a->disposition) === 'inline' && $a->id && $html && str_contains($html, 'cid:'.trim((string) $a->id, '<>'));
                if ($content === '' || $inline || $mime === 'message/delivery-status' || $mime === 'text/rfc822-headers') {
                    continue;
                }
                $name = trim(self::decode((string) ($a->getName() ?: $a->filename ?: '')));
                $attachments[] = ['name' => mb_substr($name !== '' ? basename(str_replace('\\', '/', $name)) : 'attachment', 0, 200), 'mime' => $mime, 'content' => $content];
            }
        } catch (\Throwable) {
            // Badly built mail: keep what the headers say and show the body as it is.
            $text = $split === false ? '' : mb_substr(substr($raw, $split + 4), 0, 20000);
        }
        if (trim($text) === '' && $html) {
            $text = HtmlSanitizer::toText($html);
        }

        $from = self::addresses($h['from'] ?? '')[0] ?? ['email' => '', 'name' => null];
        $contentType = strtolower($h['content-type'] ?? '');
        $bounce = str_contains($contentType, 'report-type=delivery-status') || str_contains($contentType, 'report-type="delivery-status"')
            || preg_match('/^(mailer-daemon|postmaster)@/i', $from['email']) === 1;

        return [
            'message_id' => self::ids($h['message-id'] ?? '')[0] ?? 'missing-'.sha1($head).'@local',
            'in_reply_to' => self::ids($h['in-reply-to'] ?? '')[0] ?? null,
            'references' => array_slice(self::ids($h['references'] ?? ''), -20),
            'subject' => mb_substr(trim(preg_replace('/\s+/', ' ', $h['subject'] ?? '')), 0, 255),
            'from' => $from,
            'to' => array_column(self::addresses($h['to'] ?? ''), 'email'),
            'cc' => array_column(self::addresses($h['cc'] ?? ''), 'email'),
            'reply_to' => self::addresses($h['reply-to'] ?? '')[0]['email'] ?? null,
            'date' => rescue(fn () => isset($h['date']) ? Carbon::parse($h['date']) : null, null, false),
            'text' => self::cleanText($text),
            'html' => $html,
            'attachments' => $attachments,
            'automated' => $bounce ? 'bounce' : $this->automated($h, $from['email']),
            'bounce' => $bounce,
            // The original Message-ID is quoted inside a bounce (the returned headers part).
            'bounced_ids' => $bounce && preg_match_all('/^Message-ID:\s*(<[^>\r\n]+>)/mi', substr($raw, $split ?: 0), $mm) ? array_values(array_unique(array_map(fn ($i) => self::ids($i)[0] ?? '', $mm[1]))) : [],
        ];
    }

    /** Why a message was sent by a machine (an out-of-office reply, a newsletter…), or null for a person. */
    private function automated(array $h, string $from): ?string
    {
        $auto = strtolower(trim($h['auto-submitted'] ?? 'no'));
        if ($auto !== '' && $auto !== 'no') {
            return 'auto-submitted';
        }
        if (in_array(strtolower(trim($h['precedence'] ?? '')), ['bulk', 'junk', 'list', 'auto_reply'], true)) {
            return 'precedence';
        }
        if (isset($h['x-autoreply']) || isset($h['x-autorespond']) || strtolower($h['x-auto-response-suppress'] ?? '') === 'all') {
            return 'auto-reply';
        }
        if (isset($h['list-id']) || isset($h['list-unsubscribe'])) {
            return 'list';
        }
        if (preg_match('/^(no-?reply|do-?not-?reply|noreply-[^@]*)@/i', $from)) {
            return 'no-reply';
        }

        return null;
    }

    /** @return array<string, string> lower-case names; a repeated header keeps its first value */
    private function headers(string $head): array
    {
        $out = [];
        // Unfold continuation lines first, then split.
        foreach (preg_split('/\r\n(?![ \t])/', $head) as $line) {
            if (! str_contains($line, ':')) {
                continue;
            }
            [$name, $value] = explode(':', $line, 2);
            $name = strtolower(trim($name));
            if ($name !== '' && ! isset($out[$name])) {
                $out[$name] = trim(self::decode(preg_replace('/\r\n[ \t]+/', ' ', $value)));
            }
        }

        return $out;
    }

    /** RFC 2047 words (=?UTF-8?B?…?=) to UTF-8. */
    public static function decode(string $value): string
    {
        if (! str_contains($value, '=?')) {
            return mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'ISO-8859-1');
        }
        $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');

        return $decoded === false ? $value : $decoded;
    }

    /** "<a@b> <c@d>" → ['a@b', 'c@d'] */
    public static function ids(string $value): array
    {
        preg_match_all('/<([^<>\s]{1,250})>/', $value, $m);
        if (! $m[1] && preg_match('/^\s*([^\s<>]+@[^\s<>]+)\s*$/', $value, $one)) {
            return [$one[1]];
        }

        return array_values(array_unique($m[1]));
    }

    /** @return array<int, array{email: string, name: ?string}> */
    public static function addresses(string $value): array
    {
        $out = [];
        // Split on commas that are not inside quotes.
        foreach (preg_split('/,(?=(?:[^"]*"[^"]*")*[^"]*$)/', $value) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (preg_match('/^(.*)<([^<>]+)>\s*$/', $part, $m)) {
                $email = mb_strtolower(trim($m[2]));
                $name = trim(trim($m[1]), "\"' ");
            } else {
                $email = mb_strtolower(trim($part, '<> '));
                $name = '';
            }
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $out[] = ['email' => $email, 'name' => $name !== '' ? mb_substr($name, 0, 200) : null];
            }
        }

        return $out;
    }

    private static function cleanText(string $text): string
    {
        $text = mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1');

        return trim(preg_replace("/\n{3,}/", "\n\n", str_replace(["\r\n", "\r"], "\n", $text)));
    }

    /**
     * The new part of a reply, without the quoted earlier mail ("On … wrote:", "-----Original Message-----", "> …").
     * Kept whole when cutting would leave nothing.
     */
    public static function withoutQuote(string $text): string
    {
        $patterns = [
            '/^\s*On\b[^\n]{0,300}\bwrote:\s*$/mi',                 // Gmail, Apple Mail (may wrap to two lines)
            '/^\s*On\b[^\n]{0,200}\n[^\n]{0,200}\bwrote:\s*$/mi',
            '/^\s*-{2,}\s*Original Message\s*-{2,}\s*$/mi',          // Outlook
            '/^\s*_{10,}\s*$/m',                                     // Outlook web separator
            '/^\s*From:\s.+\n\s*(Sent|Date):\s.+$/mi',               // Outlook header block
            '/^\s*Le\b[^\n]{0,300}\ba écrit\s*:\s*$/mi',
            '/^\s*Am\b[^\n]{0,300}\bschrieb[^\n]{0,100}:\s*$/mi',
        ];
        $cut = mb_strlen($text);
        foreach ($patterns as $p) {
            if (preg_match($p, $text, $m, PREG_OFFSET_CAPTURE)) {
                $cut = min($cut, mb_strlen(substr($text, 0, $m[0][1])));
            }
        }
        $new = mb_substr($text, 0, $cut);
        // A block of "> " lines at the end is the quoted mail too.
        $new = preg_replace('/(\n>[^\n]*)+\s*$/', '', "\n".$new);
        $new = trim((string) $new);

        return $new !== '' ? $new : trim($text);
    }
}
