<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A request for payment. Until it is paid it has no sale, so it has moved no stock and no money.
 * Whether it is paid, overdue or cancelled is read from the sale and its debt, never stored twice.
 */
class Invoice extends Model
{
    use BelongsToBusiness, SoftDeletes;

    protected $guarded = [];

    protected $casts = ['invoice_date' => 'date', 'due_date' => 'date', 'draft_items' => 'array', 'quote' => 'array', 'quoted_total' => 'integer'];

    /** Typed in on this invoice only, not a saved customer. */
    public function isOneTime(): bool
    {
        return $this->customer_id === null;
    }

    public function buyerName(): string
    {
        return $this->isOneTime() ? (string) $this->buyer_name : $this->customer->name;
    }

    public function buyerPhone(): ?string
    {
        return $this->isOneTime() ? $this->buyer_phone : $this->customer->phone;
    }

    public function buyerAddress(): ?string
    {
        return $this->isOneTime() ? $this->buyer_address : $this->customer->address;
    }

    public function isAwaitingPayment(): bool
    {
        return $this->sale_id === null;
    }

    /** Issued, and the sale behind it has not been refunded, returned or cancelled. */
    public function isLive(): bool
    {
        return ! $this->isAwaitingPayment() && $this->sale->status === 'completed';
    }

    /**
     * @param  string  $today  Y-m-d in the business timezone
     * @return array{0: string, 1: string} badge class and wording
     */
    public function state(string $today): array
    {
        return match (true) {
            $this->isAwaitingPayment() => $this->due_date->toDateString() < $today ? ['bad', 'Overdue'] : ['plan', 'Unpaid'],
            $this->sale->status !== 'completed' => ['bad', ucfirst($this->sale->status)],
            ($this->sale->credit?->outstanding() ?? 0) === 0 => ['ok', 'Paid'],
            $this->due_date->toDateString() < $today => ['bad', 'Overdue'],
            $this->sale->moneyReceived() > 0 => ['plan', 'Part paid'],
            default => ['plan', 'Unpaid'],
        };
    }

    /** The same rules as state(), for tabs and counts: pending | overdue | paid. */
    public function scopeInState(Builder $query, string $state, string $today): Builder
    {
        $live = fn (Builder $q) => $q->whereHas('sale', fn ($s) => $s->where('status', 'completed'));
        if ($state === 'paid') {
            return $live($query)->whereDoesntHave('sale.credit', fn ($c) => $c->owing());
        }
        $when = $state === 'overdue' ? '<' : '>=';

        return $query->where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q->whereNull('sale_id')->whereDate('due_date', $when, $today))
            ->orWhere(fn (Builder $q) => $live($q)->whereHas('sale.credit', fn ($c) => $c->owing()->whereDate('due_date', $when, $today))));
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

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }

    public function deliveryNote(): HasOne
    {
        return $this->hasOne(DeliveryNote::class);
    }
}
