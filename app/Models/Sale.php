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
