<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Money the business spent running itself. Not stock bought: that is a purchase. */
class Expense extends Model
{
    use BelongsToBusiness, SoftDeletes;

    /** The default set (spec Section 12). */
    public const CATEGORIES = ['Utilities', 'Rent', 'Supplies', 'Maintenance', 'Salaries', 'Transport', 'Delivery', 'Marketing', 'Other'];

    protected $guarded = [];

    protected $casts = ['expense_date' => 'date', 'amount' => 'integer'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }
}
