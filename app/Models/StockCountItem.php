<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

class StockCountItem extends Model
{
    use BelongsToBusiness;

    protected $guarded = [];

    protected $casts = ['recorded' => 'decimal:3', 'counted' => 'decimal:3', 'variance' => 'decimal:3', 'unit_cost' => 'integer', 'value' => 'integer'];

    /** The row it belongs to on the count sheet. */
    public function key(): string
    {
        return "{$this->product_id}:{$this->product_variant_id}";
    }
}
