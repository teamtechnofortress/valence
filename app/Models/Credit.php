<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One debt: the unpaid part of a sale, or a standalone debt (sale_id null) that is not a sale. */
class Credit extends Model
{
    use BelongsToBusiness;

    public const DEBT = 'standalone_debt';

    /** SQL form of outstanding(), for adding up and filtering. */
    public const OUTSTANDING_SQL = 'amount_owed - amount_paid - amount_returned';

    protected $guarded = [];

    protected $casts = ['due_date' => 'date', 'started_on' => 'date'];

    public function isStandalone(): bool
    {
        return $this->sale_id === null;
    }

    public function outstanding(): int
    {
        // A refunded or cancelled sale cancels its debt; the original figures stay for the record.
        return $this->status === 'cancelled' ? 0 : max(0, $this->amount_owed - $this->amount_paid - $this->amount_returned);
    }

    /** "SALE-000012" or "DEBT-000007" */
    public function reference(): string
    {
        return $this->sale?->number ?? 'DEBT-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    /**
     * @param  string  $today  Y-m-d in the business timezone
     * @return array{0: string, 1: string} badge class and wording
     */
    public function state(string $today): array
    {
        return match (true) {
            $this->status === 'cancelled' => ['off', 'Cancelled'],
            $this->outstanding() === 0 => ['ok', 'Settled'],
            $this->due_date->toDateString() < $today => ['bad', 'Overdue'],
            $this->amount_paid > 0 => ['plan', 'Part paid'],
            default => ['plan', 'Owing'],
        };
    }

    public function scopeOwing(Builder $query): Builder
    {
        return $query->where($this->getTable().'.status', '!=', 'cancelled')->whereRaw(self::OUTSTANDING_SQL.' > 0');
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /** The driver who delivered and was not paid. */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function payments(): HasMany
    {
        return $this->hasMany(CreditPayment::class);
    }
}
