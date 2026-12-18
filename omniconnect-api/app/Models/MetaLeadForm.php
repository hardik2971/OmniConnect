<?php

namespace App\Models;

/** A lead form on a Facebook Page whose leads come into this workspace's leads list. */
class MetaLeadForm extends TenantModel
{
    protected $hidden = ['leads_cursor'];

    protected function casts(): array
    {
        return ['webhook' => 'boolean', 'leads_synced_at' => 'datetime', 'leads_pass_started_at' => 'datetime'];
    }
}
