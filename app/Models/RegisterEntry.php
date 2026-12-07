<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RegisterEntry extends Model
{
    use BelongsToBusiness;

    /** Money out is stored as a negative amount. */
    public const TYPES = ['sale' => 'Sale', 'refund' => 'Refund', 'debt_payment' => 'Debt payment', 'paid_in' => 'Cash paid in', 'paid_out' => 'Cash paid out'];

    protected $guarded = [];

    protected $casts = ['amount' => 'integer'];

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
