<?php

namespace App\Services\Connectors;

use App\Models\ConnectorApiUsage;
use Illuminate\Support\Facades\DB;

/** Monthly (UTC calendar month) connector API usage roll-up per business. */
class ConnectorApiUsageService
{
    public static function currentMonthKey(): string
    {
        return now('UTC')->format('Y-m');
    }

    public function monthly(string $businessId): array
    {
        $row = ConnectorApiUsage::withoutGlobalScope('business')
            ->where('business_id', $businessId)->where('month_key', self::currentMonthKey())->first();

        return [
            'month_key' => self::currentMonthKey(),
            'total_calls' => (int) ($row->total_calls ?? 0),
            'successful_calls' => (int) ($row->successful_calls ?? 0),
            'failed_calls' => (int) ($row->failed_calls ?? 0),
            'rate_limited_calls' => (int) ($row->rate_limited_calls ?? 0),
            'last_call_at' => $row?->last_call_at,
            'limit_tier_snapshot' => $row?->limit_tier_snapshot,
            'monthly_limit_snapshot' => $row?->monthly_limit_snapshot,
        ];
    }

    public function monthlyTotal(string $businessId): int
    {
        return (int) ConnectorApiUsage::withoutGlobalScope('business')
            ->where('business_id', $businessId)->where('month_key', self::currentMonthKey())->value('total_calls');
    }

    /** total_calls always bumps; exactly one of success / failed / rate_limited bumps. */
    public function increment(string $businessId, ?string $tokenId, string $outcome, ?array $snapshot = null): void
    {
        $monthKey = self::currentMonthKey();
        $row = ConnectorApiUsage::withoutGlobalScope('business')
            ->where('business_id', $businessId)->where('month_key', $monthKey)->first();
        if (! $row) {
            try {
                $row = new ConnectorApiUsage(['month_key' => $monthKey, 'connector_api_token_id' => $tokenId]);
                $row->business_id = $businessId;
                $row->save();
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                $row = ConnectorApiUsage::withoutGlobalScope('business')
                    ->where('business_id', $businessId)->where('month_key', $monthKey)->firstOrFail();
            }
        }

        $bucket = match ($outcome) {
            'success' => 'successful_calls',
            'rate_limited' => 'rate_limited_calls',
            default => 'failed_calls',
        };

        $update = [
            'total_calls' => DB::raw('total_calls + 1'),
            $bucket => DB::raw("{$bucket} + 1"),
            'last_call_at' => now(),
            'connector_api_token_id' => $tokenId ?? $row->connector_api_token_id,
            'updated_at' => now(),
        ];
        if (! empty($snapshot['tier'])) {
            $update['limit_tier_snapshot'] = $snapshot['tier'];
        }
        if (isset($snapshot['monthly_limit'])) {
            $update['monthly_limit_snapshot'] = $snapshot['monthly_limit'];
        }

        ConnectorApiUsage::withoutGlobalScope('business')->whereKey($row->id)->update($update);
    }
}
