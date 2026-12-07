<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Goods the warehouse has sent to the store. Nothing reaches stock until they are accepted. */
class Supply extends Model
{
    use BelongsToBusiness;

    public const STATUSES = ['sent' => 'Waiting to be accepted', 'accepted' => 'Accepted', 'rejected' => 'Rejected'];

    public const TYPE = 'Internal store supply';

    protected $guarded = [];

    protected $casts = ['sent_date' => 'date', 'decided_at' => 'datetime', 'total' => 'integer'];

    /** @return array{0: string, 1: string} badge class and wording */
    public function badge(): array
    {
        return [['accepted' => 'ok', 'rejected' => 'bad'][$this->status] ?? 'plan', self::STATUSES[$this->status]];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by')->withTrashed();
    }

    public function items(): HasMany
    {
        return $this->hasMany(SupplyItem::class);
    }
}
