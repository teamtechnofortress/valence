<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SaleReturn extends Model
{
    use BelongsToBusiness;

    public const REASONS = [
        'damaged' => 'Damaged',
        'wrong_item' => 'Wrong item',
        'customer_cancelled' => 'Customer cancelled',
        'not_available' => 'Customer not available',
        'unsold' => 'Unsold by salesman',
        'no_money' => 'Customer had no money',
        'out_of_stock' => 'Product not available',
        'other' => 'Other',
    ];

    public const STATUSES = [
        'returned' => 'Returned',
        'cancelled' => 'Cancelled',
        'swapped' => 'Damaged swap',
    ];

    protected $guarded = [];

    protected $casts = [
        'returned_at' => 'datetime', 'value' => 'integer', 'debt_reduced' => 'integer',
        'money_back' => 'integer', 'store_credit' => 'integer',
    ];

    /** "₦500.00 off debt, ₦200.00 by Cash" */
    public function settlement(): string
    {
        $parts = array_filter([
            $this->debt_reduced ? money($this->debt_reduced).' off the debt' : null,
            $this->money_back ? money($this->money_back).' back by '.$this->refund_method : null,
            $this->store_credit ? money($this->store_credit).' store credit' : null,
        ]);

        return $parts ? implode(', ', $parts) : ($this->status === 'swapped' ? 'Replaced free' : '—');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleReturnItem::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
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
