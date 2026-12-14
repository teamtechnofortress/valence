<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use App\Support\TaxCalculator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Goods bought from a supplier, and what is still owed for them. */
class Purchase extends Model
{
    use BelongsToBusiness;

    /** What is still owed, in SQL. */
    public const BALANCE_SQL = '(total - returned_total - amount_paid)';

    /** Filter and badge wording (spec Section 10). */
    public const STATUSES = ['paid' => 'Paid', 'partial' => 'Partial', 'unpaid' => 'Unpaid'];

    protected $guarded = [];

    protected $casts = [
        'files' => 'array', 'purchase_date' => 'date', 'due_date' => 'date', 'tax_rate' => 'decimal:3',
        'subtotal' => 'integer', 'excise' => 'integer', 'tax' => 'integer', 'total' => 'integer', 'amount_paid' => 'integer', 'returned_total' => 'integer',
    ];

    /** Above zero we owe the supplier; below zero they owe us. */
    /**
     * "Our Records": the same prices, excise and VAT as the supplier's invoice, on what really arrived.
     * The refund expected is the supplier's total less ours.
     *
     * @return array{quantity: float, subtotal: int, excise: int, tax: int, total: int, refund: int}
     */
    public function ourRecords(): array
    {
        $items = $this->items;
        $subtotal = (int) $items->sum(fn ($i) => $i->valueReceived());
        $excise = (int) $items->sum(fn ($i) => $i->exciseReceived());
        $sum = TaxCalculator::compute($subtotal + $excise, (string) $this->tax_rate, 'exclusive');

        return [
            'quantity' => round($items->sum(fn ($i) => $i->received()), 3),
            'subtotal' => $subtotal, 'excise' => $excise, 'tax' => $sum['tax'], 'total' => $sum['total'],
            'refund' => max(0, (int) $this->total - $sum['total']),
        ];
    }

    public function balance(): int
    {
        return $this->total - $this->returned_total - $this->amount_paid;
    }

    /** What the goods we kept are worth. */
    public function netTotal(): int
    {
        return $this->total - $this->returned_total;
    }

    public function paymentStatus(): string
    {
        return match (true) {
            $this->balance() <= 0 => 'paid',
            $this->amount_paid > 0 => 'partial',
            default => 'unpaid',
        };
    }

    /** @return array{0: string, 1: string} badge class and wording */
    public function badge(): array
    {
        return match (true) {
            $this->returned_total === $this->total && $this->total > 0 && $this->amount_paid === 0 => ['off', 'Returned'],
            $this->balance() < 0 => ['plan', 'Supplier owes you'],
            default => [['paid' => 'ok', 'partial' => 'plan', 'unpaid' => 'bad'][$this->paymentStatus()], self::STATUSES[$this->paymentStatus()]],
        };
    }

    public function scopeWithPaymentStatus(Builder $query, string $status): Builder
    {
        $left = self::BALANCE_SQL;

        return match ($status) {
            'paid' => $query->whereRaw("{$left} <= 0"),
            'partial' => $query->whereRaw("{$left} > 0")->where('amount_paid', '>', 0),
            'unpaid' => $query->whereRaw("{$left} > 0")->where('amount_paid', '<=', 0),
        };
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    /** The order it was received from, if any. */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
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
        return $this->hasMany(PurchaseItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(PurchasePayment::class);
    }

    public function returns(): HasMany
    {
        return $this->hasMany(PurchaseReturn::class);
    }

    public function batches(): HasMany
    {
        return $this->hasMany(Batch::class);
    }
}
