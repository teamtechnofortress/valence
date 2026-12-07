<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Goods asked for. Nothing reaches stock until they arrive: each delivery received makes a purchase,
 * and the order stays open until everything has come.
 */
class PurchaseOrder extends Model
{
    use BelongsToBusiness;

    public const STATUSES = ['ordered' => 'Ordered', 'sent' => 'Sent', 'fulfilled' => 'Fulfilled', 'partial' => 'Part received',
        'received' => 'Received', 'closed' => 'Closed short', 'declined' => 'Declined', 'cancelled' => 'Cancelled'];

    public const ORDER_TO = ['supplier' => 'Supplier', 'warehouse' => 'My Warehouse', 'business' => 'Another Business'];

    protected $guarded = [];

    protected $casts = [
        'order_date' => 'date', 'expected_date' => 'date', 'tax_rate' => 'decimal:3',
        'subtotal' => 'integer', 'tax' => 'integer', 'total' => 'integer',
    ];

    /** The statuses it can be moved to by hand. "Received" only happens by receiving the goods. */
    public function moves(): array
    {
        $moves = match ($this->status) {
            'ordered' => ['sent', 'fulfilled', 'declined', 'cancelled'],
            'sent' => ['fulfilled', 'declined', 'cancelled'],
            'fulfilled' => ['declined', 'cancelled'],
            'partial' => ['closed'], // the rest is not coming
            default => [],
        };

        if ($this->order_to !== 'warehouse') {
            return $moves;
        }

        // Only sending a supply fulfils a warehouse order, and while one is waiting it decides what happens next.
        return $this->status === 'fulfilled' ? [] : array_values(array_diff($moves, ['fulfilled']));
    }

    public function canBeSupplied(): bool
    {
        return $this->order_to === 'warehouse' && in_array($this->status, ['ordered', 'sent'], true);
    }

    public function canBeReceived(): bool
    {
        return $this->order_to !== 'warehouse' && in_array($this->status, ['ordered', 'sent', 'fulfilled', 'partial'], true);
    }

    public function toName(): string
    {
        return $this->supplier?->name ?? self::ORDER_TO[$this->order_to];
    }

    /** @return array{0: string, 1: string} badge class and wording */
    public function badge(): array
    {
        return [['received' => 'ok', 'declined' => 'bad', 'cancelled' => 'off', 'closed' => 'off'][$this->status] ?? 'plan', self::STATUSES[$this->status]];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    public function supplies(): HasMany
    {
        return $this->hasMany(Supply::class);
    }

    /** One for each delivery received. */
    public function purchases(): HasMany
    {
        return $this->hasMany(Purchase::class);
    }
}
