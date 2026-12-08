<?php

namespace App\Models;

/** One human click on a tracked link (timestamped for per-campaign attribution). */
class TrackedLinkClick extends TenantModel
{
    protected function casts(): array
    {
        return ['clicked_at' => 'datetime'];
    }
}
