<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Money the business spent running itself. Not stock bought: that is a purchase. */
class Expense extends Model
{
    use BelongsToBusiness, SoftDeletes;

    /** The default set (spec Section 12). */
    public const CATEGORIES = ['Utilities', 'Rent', 'Supplies', 'Maintenance', 'Salaries', 'Transport', 'Delivery', 'Marketing', 'Other'];

    /** An expense counts (in reports, the dashboard and the cash register) only once the Owner has approved it. */
    public const STATUSES = ['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected'];

    protected $guarded = [];

    protected $casts = ['expense_date' => 'date', 'amount' => 'integer', 'decided_at' => 'datetime'];

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', 'approved');
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by')->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }
}
