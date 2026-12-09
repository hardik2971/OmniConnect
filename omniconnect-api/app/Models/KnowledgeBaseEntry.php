<?php

namespace App\Models;

class KnowledgeBaseEntry extends TenantModel
{
    protected $hidden = ['created_by'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
