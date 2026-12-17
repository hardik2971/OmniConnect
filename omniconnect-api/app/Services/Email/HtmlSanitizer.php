<?php

namespace App\Services\Email;

/**
 * Makes the HTML of a received email safe to show: an allow-list of tags and attributes, links only to http(s)/mailto,
 * pictures only from https, no scripts, styles sheets, forms, frames or event handlers. The browser also shows it in a
 * sandboxed frame with scripts off; this is the first of the two walls.
 */
class HtmlSanitizer
{
    public const MAX_BYTES = 512 * 1024;

    private const TAGS = [
        'a', 'abbr', 'b', 'blockquote', 'br', 'caption', 'center', 'code', 'col', 'colgroup', 'dd', 'div', 'dl', 'dt', 'em', 'font',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'i', 'img', 'li', 'ol', 'p', 'pre', 's', 'small', 'span', 'strike', 'strong', 'sub',
        'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'u', 'ul',
    ];

    /** Removed with everything inside them. */
    private const DROP = ['script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form', 'input', 'button', 'select',
        'textarea', 'link', 'meta', 'base', 'svg', 'math', 'template', 'noscript', 'title', 'head', 'audio', 'video', 'canvas'];

    private const ATTRIBUTES = ['href', 'src', 'alt', 'title', 'width', 'height', 'align', 'valign', 'colspan', 'rowspan', 'style', 'color',
        'bgcolor', 'border', 'cellpadding', 'cellspacing', 'face', 'size', 'dir'];

    public static function clean(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }
        $html = substr($html, 0, self::MAX_BYTES);
        $doc = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        // LIBXML_NONET: never fetch anything while reading.
        $doc->loadHTML('<?xml encoding="UTF-8"><html><body>'.$html.'</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $body = $doc->getElementsByTagName('body')->item(0);
        if (! $body) {
            return '';
        }
        self::walk($body);
        $out = '';
        foreach ($body->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }

        return trim($out);
    }

    private static function walk(\DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof \DOMComment || $child instanceof \DOMProcessingInstruction || $child instanceof \DOMCdataSection) {
                $node->removeChild($child);

                continue;
            }
            if (! $child instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, self::DROP, true)) {
                $node->removeChild($child);

                continue;
            }
            self::walk($child);
            if (! in_array($tag, self::TAGS, true)) {
                // Unknown wrapper (html, body, section, o:p…): keep what is inside.
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);

                continue;
            }
            self::attributes($child, $tag);
        }
    }

    private static function attributes(\DOMElement $el, string $tag): void
    {
        foreach (iterator_to_array($el->attributes) as $attr) {
            $name = strtolower($attr->name);
            $value = trim($attr->value);
            $keep = in_array($name, self::ATTRIBUTES, true);
            if ($keep && $name === 'href') {
                $keep = $tag === 'a' && preg_match('#^(https?:|mailto:)#i', $value) === 1;
            } elseif ($keep && $name === 'src') {
                $keep = $tag === 'img' && preg_match('#^https://#i', $value) === 1;
            } elseif ($keep && $name === 'style') {
                $value = self::style($value);
                $keep = $value !== '';
                if ($keep) {
                    $el->setAttribute('style', $value);
                }
            }
            if (! $keep) {
                $el->removeAttribute($attr->name);
            }
        }
        if ($tag === 'a' && $el->hasAttribute('href')) {
            $el->setAttribute('target', '_blank');
            $el->setAttribute('rel', 'noopener noreferrer nofollow');
        }
    }

    /** Inline CSS without anything that can load or run something. */
    private static function style(string $css): string
    {
        $css = html_entity_decode($css, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $css = preg_replace('#/\*.*?\*/#s', '', $css);
        if (preg_match('/expression|javascript:|vbscript:|url\s*\(|@import|behavior|-moz-binding|\\\\/i', $css)) {
            return '';
        }

        return trim(mb_substr($css, 0, 2000));
    }

    /** Readable text from HTML, for mail that has no plain part. */
    public static function toText(string $html): string
    {
        $html = preg_replace('#<(script|style|head)[^>]*>.*?</\1>#is', '', substr($html, 0, self::MAX_BYTES));
        $html = preg_replace('#<br\s*/?>#i', "\n", $html);
        $html = preg_replace('#</(p|div|tr|h[1-6]|li|table|blockquote)>#i', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+/", ' ', $text);

        return trim(preg_replace("/\n\s*\n\s*\n+/", "\n\n", $text));
    }
}
