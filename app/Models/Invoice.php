<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An invoice is the paper for a sale on credit. A draft has no sale yet, so it has moved nothing.
 * Whether it is paid, overdue or cancelled is read from the sale and its debt, never stored twice.
 */
class Invoice extends Model
{
    use BelongsToBusiness, SoftDeletes;

    protected $guarded = [];

    protected $casts = ['invoice_date' => 'date', 'due_date' => 'date', 'draft_items' => 'array'];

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

    public function isDraft(): bool
    {
        return $this->sale_id === null;
    }

    /** Issued, and the sale behind it has not been refunded, returned or cancelled. */
    public function isLive(): bool
    {
        return ! $this->isDraft() && $this->sale->status === 'completed';
    }

    /**
     * @param  string  $today  Y-m-d in the business timezone
     * @return array{0: string, 1: string} badge class and wording
     */
    public function state(string $today): array
    {
        return match (true) {
            $this->isDraft() => ['off', 'Draft'],
            $this->sale->status !== 'completed' => ['bad', ucfirst($this->sale->status)],
            ($this->sale->credit?->outstanding() ?? 0) === 0 => ['ok', 'Paid'],
            $this->due_date->toDateString() < $today => ['bad', 'Overdue'],
            default => ['plan', 'Pending'],
        };
    }

    /** The same rules as state(), for tabs and counts: draft | pending | overdue | paid. */
    public function scopeInState(Builder $query, string $state, string $today): Builder
    {
        if ($state === 'draft') {
            return $query->whereNull('sale_id');
        }
        $live = $query->whereHas('sale', fn ($s) => $s->where('status', 'completed'));

        return match ($state) {
            'paid' => $live->whereDoesntHave('sale.credit', fn ($c) => $c->owing()),
            'overdue' => $live->whereHas('sale.credit', fn ($c) => $c->owing()->whereDate('due_date', '<', $today)),
            'pending' => $live->whereHas('sale.credit', fn ($c) => $c->owing()->whereDate('due_date', '>=', $today)),
        };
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
