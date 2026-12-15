<?php

namespace App\Services\Knowledge;

use Smalot\PdfParser\Parser;

/** Turns an uploaded file or a web page into plain text. Throws \InvalidArgumentException with a message for the user. */
class TextExtractor
{
    /** PDF needs the smalot/pdfparser package; until it is installed, PDF uploads are refused with a clear message. */
    public static function canReadPdf(): bool
    {
        return class_exists(Parser::class);
    }

    /** @return list<string> */
    public static function extensions(): array
    {
        return array_merge(['txt', 'md', 'csv', 'json', 'docx'], self::canReadPdf() ? ['pdf'] : []);
    }

    public function file(string $bytes, string $extension): string
    {
        return match ($extension) {
            'csv' => $this->rows($this->csv($this->utf8($bytes))),
            'json' => $this->json($bytes),
            'docx' => $this->docx($bytes),
            'pdf' => $this->pdf($bytes),
            default => $this->utf8($bytes),
        };
    }

    /** The readable text of a page, without menus, scripts and styles. @return array{title: ?string, text: string} */
    public function html(string $html): array
    {
        $doc = new \DOMDocument;
        // Without this hint libxml reads UTF-8 pages as Latin-1.
        @$doc->loadHTML('<?xml encoding="UTF-8">'.$this->utf8($html), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($doc);
        $title = trim((string) $xpath->evaluate('string(//title)'));
        foreach (iterator_to_array($xpath->query('//script|//style|//noscript|//svg|//nav|//footer|//form|//iframe|//template|//head|//comment()')) as $node) {
            $node->parentNode?->removeChild($node);
        }
        foreach (iterator_to_array($xpath->query('//p|//div|//li|//br|//h1|//h2|//h3|//h4|//h5|//h6|//tr|//section|//article|//dt|//dd|//blockquote')) as $node) {
            $node->parentNode?->insertBefore($doc->createTextNode("\n"), $node->nextSibling);
            $node->insertBefore($doc->createTextNode("\n"), $node->firstChild);
        }
        foreach (iterator_to_array($xpath->query('//td|//th')) as $cell) {
            $cell->appendChild($doc->createTextNode(' '));
        }

        return ['title' => $title !== '' ? mb_substr($title, 0, 255) : null, 'text' => (string) $doc->textContent];
    }

    /** "Header: value" lines, so each row still makes sense on its own. */
    public function rows(array $rows): string
    {
        $rows = array_values(array_filter($rows, fn ($r) => array_filter($r, fn ($c) => trim((string) $c) !== '')));
        if (count($rows) < 2) {
            return implode("\n", array_map(fn ($r) => implode(', ', $r), $rows));
        }
        $head = array_shift($rows);

        return implode("\n\n", array_map(function ($row) use ($head) {
            $lines = [];
            foreach ($row as $i => $cell) {
                if (trim((string) $cell) !== '') {
                    $lines[] = trim((string) ($head[$i] ?? '')) !== '' ? trim((string) $head[$i]).': '.trim((string) $cell) : trim((string) $cell);
                }
            }

            return implode("\n", $lines);
        }, $rows));
    }

    private function csv(string $text): array
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $text);
        rewind($stream);
        $first = explode("\n", $text, 2)[0];
        $separator = collect([',', ';', "\t"])->sortByDesc(fn ($s) => substr_count($first, $s))->first();
        $rows = [];
        while (($row = fgetcsv($stream, null, $separator, '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($stream);

        return $rows;
    }

    private function json(string $bytes): string
    {
        $data = json_decode($this->utf8($bytes), true);
        if (! is_array($data)) {
            throw new \InvalidArgumentException('This JSON file could not be read.');
        }
        $flat = function (array $node, string $prefix = '') use (&$flat): array {
            $lines = [];
            foreach ($node as $key => $value) {
                $name = $prefix === '' ? (string) $key : $prefix.' '.$key;
                if (is_array($value)) {
                    array_push($lines, ...$flat($value, $name));
                } elseif ($value !== null && $value !== '') {
                    $lines[] = $name.': '.(is_bool($value) ? ($value ? 'yes' : 'no') : $value);
                }
            }

            return $lines;
        };

        // A list of records becomes one paragraph per record.
        return array_is_list($data)
            ? implode("\n\n", array_map(fn ($row) => is_array($row) ? implode("\n", $flat($row)) : (string) $row, $data))
            : implode("\n", $flat($data));
    }

    private function docx(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'kb');
        try {
            file_put_contents($path, $bytes);
            $zip = new \ZipArchive;
            if ($zip->open($path) !== true) {
                throw new \InvalidArgumentException('This Word file could not be opened.');
            }
            $stat = $zip->statName('word/document.xml');
            $xml = $stat && $stat['size'] < 50_000_000 ? $zip->getFromName('word/document.xml') : false;
            $zip->close();
        } finally {
            @unlink($path);
        }
        if ($xml === false) {
            throw new \InvalidArgumentException('This Word file has no readable text.');
        }

        return html_entity_decode(strip_tags(str_replace(['</w:p>', '</w:tc>', '<w:br/>', '<w:tab/>'], ["\n", ' ', "\n", ' '], $xml)), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private function pdf(string $bytes): string
    {
        if (! self::canReadPdf()) {
            throw new \InvalidArgumentException('PDF files can\'t be read on this server yet. Save the file as Word or text and upload that.');
        }
        try {
            $text = (new Parser)->parseContent($bytes)->getText();
        } catch (\Throwable) {
            throw new \InvalidArgumentException('This PDF could not be read. It may be damaged or protected with a password.');
        }
        if (trim($text) === '') {
            throw new \InvalidArgumentException('This PDF has no text. Scanned pages can\'t be read.');
        }

        return $text;
    }

    private function utf8(string $bytes): string
    {
        $bytes = preg_replace('/^\xEF\xBB\xBF/', '', $bytes);
        if (str_starts_with($bytes, "\xFF\xFE") || str_starts_with($bytes, "\xFE\xFF")) {
            return (string) mb_convert_encoding($bytes, 'UTF-8', 'UTF-16');
        }

        return mb_check_encoding($bytes, 'UTF-8') ? $bytes : (string) mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
    }
}
