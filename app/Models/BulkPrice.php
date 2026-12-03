<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A crate/pack/carton price tier — lets a bulk unit be sold as a unit without
 * breaking it into singles (spec Section 9).
 */
class BulkPrice extends Model
{
    use BelongsToBusiness;

    protected $table = 'product_bulk_prices';

    protected $guarded = [];

    protected $casts = [
        'units_per_bulk' => 'integer',
        'price' => 'integer',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
