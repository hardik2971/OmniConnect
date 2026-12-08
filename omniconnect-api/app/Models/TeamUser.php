<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\Pivot;

/** team_user pivot (UUID primary key, so attach() goes through this class). */
class TeamUser extends Pivot
{
    use HasUuids;

    protected $table = 'team_user';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];
}
