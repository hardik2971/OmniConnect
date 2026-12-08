<?php

namespace App\Models\Concerns;

use App\Models\Business;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tenancy: every query is scoped to the active business, and new rows are stamped with it.
 * Use Model::withoutGlobalScope('business') only in system code (webhooks, schedulers) that sets business_id explicitly.
 */
trait BelongsToBusiness
{
    public static function bootBelongsToBusiness(): void
    {
        static::addGlobalScope('business', function (Builder $builder) {
            if ($id = Tenant::id()) {
                $builder->where($builder->getModel()->getTable().'.business_id', $id);
            }
        });

        static::creating(function ($model) {
            if (empty($model->business_id) && ($id = Tenant::id())) {
                $model->business_id = $id;
            }
        });
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
