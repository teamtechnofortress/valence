<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Goes out with the drinks. Its LPO number is the invoice number. */
class DeliveryNote extends Model
{
    use BelongsToBusiness, SoftDeletes;

    protected $guarded = [];

    protected $casts = ['noted_on' => 'date'];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
