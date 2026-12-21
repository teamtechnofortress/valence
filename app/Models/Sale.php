<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Sale extends Model
{
    use BelongsToBusiness;

    protected $guarded = [];

    protected $casts = ['sold_at' => 'datetime', 'is_backdated' => 'boolean', 'tax_rate' => 'decimal:3'];

    /** Without "view all team transactions" a user sees only their own sales. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->hasPermission('dashboard.view_all_team') ? $query : $query->where($this->getTable().'.user_id', $user->id);
    }

    public function isRefunded(): bool
    {
        return $this->status === 'refunded';
    }

    /** What the sale is worth once anything that came back is taken off. */
    public function netTotal(): int
    {
        return (int) $this->total - (int) $this->returned_total;
    }

    /** The part of a charge (VAT, discount) that stays with what the sale is still worth. */
    public function keptShare(int|string|null $charge, int $net): int
    {
        return $this->total > 0 ? (int) round((int) $charge * $net / (int) $this->total) : 0;
    }

    /** @return array{0: string, 1: string} badge class and wording */
    public function statusBadge(): array
    {
        return match (true) {
            $this->status === 'refunded' => ['bad', 'Refunded'],
            $this->status === 'cancelled' => ['bad', 'Cancelled'],
            $this->status === 'returned' => ['bad', 'Returned'],
            $this->credit?->outstanding() > 0 => ['plan', 'Owing '.money($this->credit->outstanding())],
            $this->returned_total > 0 => ['off', 'Part returned'],
            default => ['ok', 'Completed'],
        };
    }

    public function returns(): HasMany
    {
        return $this->hasMany(SaleReturn::class);
    }

    public function heldLoads(): HasMany
    {
        return $this->hasMany(HeldLoad::class);
    }

    /** Money actually received for this sale: at the till, plus anything paid off the credit since. */
    public function moneyReceived(): int
    {
        return (int) $this->amount_paid + (int) $this->credit?->amount_paid;
    }

    public function refund(): HasOne
    {
        return $this->hasOne(Refund::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function registerEntries(): HasMany
    {
        return $this->hasMany(RegisterEntry::class);
    }

    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class);
    }

    public function delivery(): HasOne
    {
        return $this->hasOne(Delivery::class);
    }

    public function credit(): HasOne
    {
        return $this->hasOne(Credit::class);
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
}
