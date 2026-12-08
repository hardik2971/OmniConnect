<?php

namespace App\Services\Payments;

/**
 * Renders a payment QR "poster": the code plus the merchant name, the amount and who
 * settles the money, so a code arriving in WhatsApp gives the customer something to check
 * before paying. PNG via GD (WhatsApp rejects SVG); SVG is offered when GD is unavailable.
 */
final class QrPoster
{
    public static function canRenderPng(): bool
    {
        return function_exists('imagecreatetruecolor') && function_exists('imagepng');
    }

    /** A bare QR PNG for $text (module scale $scale px, 4-module quiet zone). */
    public static function qrPng(string $text, int $scale = 8): string
    {
        return self::posterPng($text, [], $scale);
    }

    /**
     * @param  string[]  $lines  caption lines drawn under the code (ASCII-folded)
     */
    public static function posterPng(string $text, array $lines, int $scale = 8): string
    {
        if (! self::canRenderPng()) {
            throw new \RuntimeException('The GD extension is required to render QR images.');
        }
        $qr = QrCode::encode($text);
        $quiet = 4;
        $codePx = ($qr->size + $quiet * 2) * $scale;
        $font = 5;
        $lineH = imagefontheight($font) + 8;
        $lines = array_values(array_filter(array_map(fn ($l) => self::ascii((string) $l), $lines), fn ($l) => $l !== ''));
        $wrapped = [];
        $maxChars = max(10, intdiv($codePx - 20, imagefontwidth($font)));
        foreach ($lines as $line) {
            foreach (explode("\n", wordwrap($line, $maxChars, "\n", true)) as $part) {
                $wrapped[] = $part;
            }
        }
        $height = $codePx + ($wrapped ? count($wrapped) * $lineH + 16 : 0);

        $img = imagecreatetruecolor($codePx, $height);
        $white = imagecolorallocate($img, 255, 255, 255);
        $black = imagecolorallocate($img, 0, 0, 0);
        $grey = imagecolorallocate($img, 70, 70, 70);
        imagefilledrectangle($img, 0, 0, $codePx, $height, $white);

        for ($y = 0; $y < $qr->size; $y++) {
            for ($x = 0; $x < $qr->size; $x++) {
                if ($qr->modules[$y][$x]) {
                    $px = ($x + $quiet) * $scale;
                    $py = ($y + $quiet) * $scale;
                    imagefilledrectangle($img, $px, $py, $px + $scale - 1, $py + $scale - 1, $black);
                }
            }
        }

        $y = $codePx;
        foreach ($wrapped as $i => $line) {
            $w = strlen($line) * imagefontwidth($font);
            imagestring($img, $font, max(0, intdiv($codePx - $w, 2)), $y, $line, $i === 0 ? $black : $grey);
            $y += $lineH;
        }

        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
        imagedestroy($img);

        return $png;
    }

    /** Vector fallback (not accepted by WhatsApp, fine for a browser preview). */
    public static function qrSvg(string $text, int $scale = 8): string
    {
        $qr = QrCode::encode($text);
        $quiet = 4;
        $dim = ($qr->size + $quiet * 2) * $scale;
        $rects = '';
        for ($y = 0; $y < $qr->size; $y++) {
            for ($x = 0; $x < $qr->size; $x++) {
                if ($qr->modules[$y][$x]) {
                    $rects .= sprintf('<rect x="%d" y="%d" width="%d" height="%d"/>', ($x + $quiet) * $scale, ($y + $quiet) * $scale, $scale, $scale);
                }
            }
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" width="'.$dim.'" height="'.$dim.'" viewBox="0 0 '.$dim.' '.$dim.'">'
            .'<rect width="100%" height="100%" fill="#fff"/><g fill="#000">'.$rects.'</g></svg>';
    }

    private static function ascii(string $value): string
    {
        $folded = function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value) : false;
        $folded = $folded === false ? preg_replace('/[^\x20-\x7E]/', '', $value) : $folded;

        return trim((string) preg_replace('/[^\x20-\x7E]/', '', (string) $folded));
    }
}
