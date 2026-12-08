<?php

namespace App\Services\Bot;

use App\Models\ChatbotSettings;
use App\Support\Tenant;

/** Account-level chatbot settings (current tenant). */
class ChatbotSettingsService
{
    public const FIELDS = [
        'fallback_enabled', 'fallback_message', 'fallback_max_triggers', 'timer_minutes',
        'exit_notification_enabled', 'exit_notification_message', 'exit_notification_minutes_before', 'default_flow_id',
    ];

    /** The settings, or defaults (no write) when none exist. */
    public function get(?string $businessId = null): array
    {
        $businessId ??= Tenant::idOrFail();
        $row = ChatbotSettings::withoutGlobalScope('business')->where('business_id', $businessId)->first();

        return $row ? $this->toData($row) : ChatbotSettings::DEFAULTS;
    }

    public function upsert(array $data): array
    {
        $row = ChatbotSettings::query()->firstOrCreate([], ChatbotSettings::DEFAULTS);
        $row->fill(array_intersect_key($data, array_flip(self::FIELDS)))->save();

        return $this->toData($row->fresh());
    }

    private function toData(ChatbotSettings $row): array
    {
        $out = [];
        foreach (self::FIELDS as $f) {
            $out[$f] = $row->{$f};
        }

        return $out;
    }
}
