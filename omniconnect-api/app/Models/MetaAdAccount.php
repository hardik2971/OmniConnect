<?php

namespace App\Models;

/** A Meta ad account this business chose to see and manage here. */
class MetaAdAccount extends TenantModel
{
    /** Currencies Meta counts in whole units instead of hundredths. */
    private const WHOLE = ['CLP', 'COP', 'CRC', 'HUF', 'ISK', 'IDR', 'JPY', 'KRW', 'PYG', 'TWD', 'VND'];

    protected function casts(): array
    {
        return ['is_default' => 'boolean'];
    }

    public function toMinor(float $amount): int
    {
        return (int) round($amount * $this->unit());
    }

    public function fromMinor(mixed $amount): ?float
    {
        return is_numeric($amount) && $amount > 0 ? round($amount / $this->unit(), 2) : null;
    }

    private function unit(): int
    {
        return in_array($this->currency, self::WHOLE, true) ? 1 : 100;
    }
}
