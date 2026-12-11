<?php

namespace App\Models\Concerns;

use App\Models\PriceChange;
use App\Models\Product;
use Illuminate\Database\Eloquent\Model;

/** Keeps the old cost and selling price whenever a product or variant is saved with a new one. */
trait RecordsPriceChanges
{
    public static function bootRecordsPriceChanges(): void
    {
        static::updated(function (Model $model) {
            // A product with variants only mirrors its cheapest variant, which records itself.
            if (! $model->wasChanged(['cost', 'selling_price']) || ($model instanceof Product && $model->has_variants)) {
                return;
            }
            PriceChange::create([
                'business_id' => $model->business_id,
                'product_id' => $model instanceof Product ? $model->id : $model->product_id,
                'product_variant_id' => $model instanceof Product ? null : $model->id,
                'user_id' => auth()->id(),
                'old_cost' => (int) $model->getOriginal('cost'),
                'new_cost' => (int) $model->cost,
                'old_price' => (int) $model->getOriginal('selling_price'),
                'new_price' => (int) $model->selling_price,
            ]);
        });
    }
}
