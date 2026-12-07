<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

class PurchaseOrderItem extends Model
{
    use BelongsToBusiness;

    protected $guarded = [];

    protected $casts = [
        'units_per_bulk' => 'integer', 'quantity' => 'decimal:3', 'received_quantity' => 'decimal:3',
        'unit_cost' => 'integer', 'line_total' => 'integer',
    ];

    /** Ordered but not yet arrived. */
    public function remaining(): float
    {
        return max(0, round((float) $this->quantity - (float) $this->received_quantity, 3));
    }

    public function unitLabel(): string
    {
        return $this->unit.($this->units_per_bulk > 1 ? " of {$this->units_per_bulk}" : '');
    }
}
