<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Taking one sale's drinks to the customer: Pending → Assigned → Out for delivery → Delivered.
 * "Cancelled" is never stored: it is read from the sale, if that was cancelled before delivery.
 */
class Delivery extends Model
{
    use BelongsToBusiness;

    public const STATUSES = ['pending' => 'Pending', 'assigned' => 'Assigned', 'out' => 'Out for delivery', 'delivered' => 'Delivered'];

    protected $guarded = [];

    protected $casts = ['driver_id' => 'integer', 'delivery_date' => 'date', 'out_at' => 'datetime', 'delivered_at' => 'datetime'];

    public function isDelivered(): bool
    {
        return $this->status === 'delivered';
    }

    public function isCancelled(): bool
    {
        return ! $this->isDelivered() && $this->sale->status !== 'completed';
    }

    /** @return array{0: string, 1: string} badge class and wording */
    public function badge(): array
    {
        if ($this->isCancelled()) {
            return ['bad', 'Cancelled'];
        }

        return [match ($this->status) {
            'delivered' => 'ok', 'pending' => 'off', default => 'plan',
        }, self::STATUSES[$this->status]];
    }

    /** The same rules as badge(), for filters and counts: one of STATUSES, or "cancelled". */
    public function scopeInState(Builder $query, string $state): Builder
    {
        $live = fn (Builder $q) => $q->whereHas('sale', fn ($s) => $s->where('status', 'completed'));

        return match ($state) {
            'delivered' => $query->where('status', 'delivered'),
            'cancelled' => $query->where('status', '!=', 'delivered')->whereHas('sale', fn ($s) => $s->where('status', '!=', 'completed')),
            default => $live($query->where('status', $state)),
        };
    }

    public function driverName(): ?string
    {
        return $this->isDelivered() ? $this->driver_name : $this->driver?->name;
    }

    public function vehicleName(): ?string
    {
        return $this->isDelivered() ? $this->vehicle : $this->driver?->vehicle;
    }

    /** What people know it by: the invoice number, or the sale number for a till sale. */
    public function reference(): string
    {
        return $this->sale->invoice?->number ?? $this->sale->number;
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
