<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use App\Models\Concerns\RecordsPriceChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductVariant extends Model
{
    use BelongsToBusiness, RecordsPriceChanges;

    protected $guarded = [];

    protected $casts = [
        'cost' => 'integer',
        'selling_price' => 'integer',
        'stock' => 'decimal:3',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** "Red / XL", "Blue", "Large" — whichever axes are set. */
    public function label(): string
    {
        return collect([$this->color, $this->size])->filter()->implode(' / ') ?: '—';
    }
}
