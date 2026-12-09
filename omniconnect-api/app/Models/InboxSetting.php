<?php

namespace App\Models;

/** Workspace-wide team inbox rules (one row per business): auto-assignment, open-chat cap, auto-solve. */
class InboxSetting extends TenantModel
{
    protected $table = 'inbox_settings';

    public const MODES = ['off', 'round_robin', 'least_busy'];

    public const DEFAULTS = ['auto_assign_mode' => 'off', 'max_open_per_agent' => 0, 'auto_resolve_hours' => 0];

    protected function casts(): array
    {
        return ['max_open_per_agent' => 'integer', 'auto_resolve_hours' => 'integer'];
    }
}
