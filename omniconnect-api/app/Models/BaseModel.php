<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Base for every OmniConnect model: UUID v4 keys, mass-assignable except id/business_id. */
abstract class BaseModel extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'business_id'];

    public function newUniqueId(): string
    {
        return (string) \Illuminate\Support\Str::uuid();
    }
}
