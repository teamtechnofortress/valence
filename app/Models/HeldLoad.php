<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Unsold drinks kept aside for a salesman: not in stock, and still on what he owes. */
class HeldLoad extends Model
{
    use BelongsToBusiness;

    protected $guarded = [];

    protected $casts = [
        'quantity' => 'decimal:3', 'stocked_quantity' => 'decimal:3', 'sold_quantity' => 'decimal:3',
        'value' => 'integer', 'held_at' => 'datetime',
    ];

    /** How much is still being held, in thousandths. */
    public function remainingMilli(): int
    {
        return (int) round(((float) $this->quantity - (float) $this->stocked_quantity - (float) $this->sold_quantity) * 1000);
    }

    public function remaining(): string
    {
        return rtrim(rtrim(number_format($this->remainingMilli() / 1000, 3, '.', ''), '0'), '.');
    }

    /** What the drinks still held are worth. */
    public function remainingValue(): int
    {
        $whole = (int) round((float) $this->quantity * 1000);

        return $whole > 0 ? (int) round($this->value * $this->remainingMilli() / $whole) : 0;
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(SaleItem::class, 'sale_item_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
