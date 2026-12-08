<?php

namespace App\Models;

class TemplateCatalog extends BaseModel
{
    protected $table = 'template_catalog';

    protected function casts(): array
    {
        return [
            'header' => 'array',
            'buttons' => 'array',
            'samples' => 'array',
            'is_top' => 'boolean',
            'is_new' => 'boolean',
        ];
    }
}
