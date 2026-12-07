<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Goods sent back to the supplier. */
class PurchaseReturn extends Model
{
    use BelongsToBusiness;

    public const REASONS = ['damaged' => 'Damaged', 'expired' => 'Expired or near expiry', 'wrong' => 'Wrong item or too many', 'other' => 'Other'];

    protected $guarded = [];

    protected $casts = ['value' => 'integer', 'returned_at' => 'datetime'];

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseReturnItem::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
