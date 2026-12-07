<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Drinks that can no longer be sold. Only approved records have left stock or count as a loss,
 * so every figure reads them through approved().
 */
class DamagedStock extends Model
{
    use BelongsToBusiness;

    protected $table = 'damaged_stock';

    /** What can be chosen when recording; a customer swap is written by Returns. */
    public const REASONS = ['broken' => 'Broken', 'spoilt' => 'Leaking or spoilt', 'expired' => 'Expired', 'other' => 'Other'];

    public const SWAP = 'customer_swap';

    /** @var array<string, string> badge class for each status */
    public const BADGES = ['pending' => 'plan', 'approved' => 'ok', 'rejected' => 'bad'];

    protected $guarded = [];

    protected $casts = ['quantity' => 'decimal:3', 'base_units' => 'decimal:3', 'units_per_bulk' => 'integer', 'value' => 'integer', 'damaged_on' => 'date', 'sent_back_on' => 'date', 'decided_at' => 'datetime'];

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', 'approved');
    }

    public function number(): string
    {
        return 'DMG-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    public function reasonLabel(): string
    {
        return self::REASONS[$this->reason] ?? 'Swapped for a customer';
    }

    public function unitLabel(): string
    {
        return $this->unit.($this->units_per_bulk > 1 ? " of {$this->units_per_bulk}" : '');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** Who it was sent back to, if it has been. */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function saleReturn(): BelongsTo
    {
        return $this->belongsTo(SaleReturn::class);
    }
}
