<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseItem extends Model
{
    use BelongsToBusiness;

    protected $guarded = [];

    protected $casts = [
        'expiry_date' => 'date', 'unit_cost' => 'integer', 'selling_price' => 'integer', 'line_total' => 'integer',
        'quantity' => 'decimal:3', 'base_units' => 'decimal:3', 'returned_quantity' => 'decimal:3', 'units_per_bulk' => 'integer',
    ];

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    /** "Crate of 24", or just "Crate". */
    public function unitLabel(): string
    {
        return $this->unit.($this->units_per_bulk > 1 ? " of {$this->units_per_bulk}" : '');
    }

    /** Excise on the whole line, in kobo. */
    public function excise(): int
    {
        return intdiv((int) $this->excise_each * (int) round((float) $this->quantity * 1000) + 500, 1000);
    }
}
