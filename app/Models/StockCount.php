<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A physical count. Once saved it waits for approval; only approval changes stock. */
class StockCount extends Model
{
    use BelongsToBusiness;

    public const STATUSES = ['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected'];

    protected $guarded = [];

    protected $casts = ['variance_value' => 'integer', 'counted_at' => 'datetime', 'decided_at' => 'datetime', 'auto_approved' => 'boolean'];

    /** @return array{0: string, 1: string} badge class and wording */
    public function badge(): array
    {
        return [['approved' => 'ok', 'rejected' => 'bad'][$this->status] ?? 'plan', self::STATUSES[$this->status] ?? 'Draft'];
    }

    public function counter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by')->withTrashed();
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockCountItem::class);
    }
}
