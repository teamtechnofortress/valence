<?php

namespace App\Models\Concerns;

use App\Models\Business;
use App\Support\BusinessContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait BelongsToBusiness
{
    public static function bootBelongsToBusiness(): void
    {
        static::addGlobalScope('business', function (Builder $query) {
            $id = app(BusinessContext::class)->businessId();
            if ($id !== null) {
                $query->where($query->getModel()->getTable().'.business_id', $id);
            }
        });

        static::creating(function ($model) {
            if ($model->business_id === null) {
                $model->business_id = app(BusinessContext::class)->businessId();
            }
        });
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
