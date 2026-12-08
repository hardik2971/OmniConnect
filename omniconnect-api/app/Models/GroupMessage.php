<?php

namespace App\Models;

class GroupMessage extends TenantModel
{
    protected function casts(): array
    {
        return [
            'template_variables' => 'array',
            'sent_at' => 'datetime',
        ];
    }

    public function pin(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(GroupMessagePin::class);
    }
}
