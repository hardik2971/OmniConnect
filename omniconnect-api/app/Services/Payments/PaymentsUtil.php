<?php

namespace App\Services\Payments;

use Illuminate\Http\Client\Response;

/** Money / provider helpers shared by the Razorpay (paise) and Creem (cents) stacks. */
final class PaymentsUtil
{
    public static function toMinor(float|int|string $major): int
    {
        return (int) round(((float) $major) * 100);
    }

    public static function toMajor(int|float|null $minor): float
    {
        return round((float) $minor) / 100;
    }

    /**
     * What the buyer's public /pay/complete page may see about a payment request (no session, keyed by
     * the request UUID): the outcome, amount, description and merchant name — all shown at checkout.
     *
     * @param  int|null  $amountMinor  requested amount (null for open amounts)
     */
    public static function publicStatus(string $provider, string $status, int $paymentsCount, ?int $amountMinor, int $receivedMinor,
        string $currency, ?string $description, ?string $merchant, ?\DateTimeInterface $paidAt): array
    {
        $result = match (true) {
            $status === PaymentConstants::STATUS_PAID || $paymentsCount > 0 => 'paid',
            $status === PaymentConstants::STATUS_ACTIVE => 'pending',
            default => 'failed', // expired or cancelled before any payment arrived
        };
        $minor = $receivedMinor ?: $amountMinor;

        return [
            'provider' => $provider,
            'result' => $result,
            'status' => $status,
            'amount' => $minor ? self::toMajor($minor) : null,
            'currency' => $currency,
            'description' => $description,
            'merchant' => $merchant,
            'paid_at' => $paidAt?->format(DATE_ATOM),
        ];
    }

    public static function formatAmount(float|int|string $major, ?string $currency = 'INR'): string
    {
        $currency = strtoupper($currency ?: 'INR');
        $symbols = ['INR' => '₹', 'USD' => '$', 'EUR' => '€', 'GBP' => '£'];
        $value = number_format((float) $major, 2, '.', ',');

        return isset($symbols[$currency]) ? $symbols[$currency].$value : $value.' '.$currency;
    }

    public static function formatMinor(int|float|null $minor, ?string $currency = 'INR'): string
    {
        return self::formatAmount(self::toMajor($minor), $currency);
    }

    /** Razorpay serialises empty notes as []; normalise any notes/metadata to a string map. */
    public static function notesToRecord(mixed $notes): array
    {
        if (! is_array($notes) || array_is_list($notes)) {
            return [];
        }
        $out = [];
        foreach ($notes as $k => $v) {
            if ($v !== null && ! is_array($v)) {
                $out[(string) $k] = (string) $v;
            }
        }

        return $out;
    }

    /** Human-readable error out of a Razorpay / Creem error response. */
    public static function providerError(?Response $response, string $fallback): string
    {
        if (! $response) {
            return $fallback;
        }
        $json = $response->json();
        $desc = data_get($json, 'error.description') ?? data_get($json, 'message') ?? data_get($json, 'error');
        if (is_array($desc)) {
            $desc = implode(', ', array_filter($desc, 'is_string'));
        }

        return is_string($desc) && $desc !== '' ? $desc : $fallback;
    }

    public static function digitsOnly(?string $value): string
    {
        return preg_replace('/\D+/', '', (string) $value) ?? '';
    }

    /** A QR caption trimmed to Meta's caption limit without losing the trailing URL. */
    public static function clampQrCaption(string $caption, string $url): string
    {
        $max = CreemConstants::QR_CAPTION_MAX_LENGTH;
        if (mb_strlen($caption) <= $max) {
            return $caption;
        }
        if ($url === '' || ! str_ends_with($caption, $url)) {
            return rtrim(mb_substr($caption, 0, $max));
        }
        if (mb_strlen($url) >= $max) {
            return $url;
        }
        $head = rtrim(mb_substr($caption, 0, $max - mb_strlen($url) - 1));
        $boundary = mb_strrpos($head, ' ');
        $kept = $boundary !== false && $boundary > 0 ? mb_substr($head, 0, $boundary) : $head;

        return $kept !== '' ? $kept."\n".$url : $url;
    }
}
