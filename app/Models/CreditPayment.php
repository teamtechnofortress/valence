<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Money received against a debt after the day it was taken on. A removed one was entered wrongly. */
class CreditPayment extends Model
{
    use BelongsToBusiness, SoftDeletes;

    protected $guarded = [];

    protected $casts = ['amount' => 'integer', 'paid_at' => 'datetime'];

    public function credit(): BelongsTo
    {
        return $this->belongsTo(Credit::class);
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
