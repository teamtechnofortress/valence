<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Credit extends Model
{
    use BelongsToBusiness;

    protected $guarded = [];

    protected $casts = ['due_date' => 'date'];

    public function outstanding(): int
    {
        // A refunded or cancelled sale cancels its debt; the original figures stay for the record.
        return $this->status === 'cancelled' ? 0 : max(0, $this->amount_owed - $this->amount_paid - $this->amount_returned);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }
}
