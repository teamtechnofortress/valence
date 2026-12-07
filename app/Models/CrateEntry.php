<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One movement on the crate ledger. Balance = out − returned − damaged, added up over these rows.
 * entry_date is kept as plain Y-m-d text so date filters compare the same on every database.
 */
class CrateEntry extends Model
{
    use BelongsToBusiness;

    protected $table = 'crate_ledger';

    protected $guarded = [];

    protected $casts = ['crates_out' => 'integer', 'crates_returned' => 'integer', 'crates_damaged' => 'integer'];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function crateType(): BelongsTo
    {
        return $this->belongsTo(CrateType::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function saleReturn(): BelongsTo
    {
        return $this->belongsTo(SaleReturn::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function what(): string
    {
        return match (true) {
            $this->crates_out > 0 => 'Out with sale',
            $this->crates_out < 0 => 'Came back with returned drinks',
            default => 'Crate return',
        };
    }
}
