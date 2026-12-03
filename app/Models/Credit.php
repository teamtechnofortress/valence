<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

class Credit extends Model
{
    use BelongsToBusiness;

    protected $guarded = [];

    protected $casts = ['due_date' => 'date'];

    public function outstanding(): int
    {
        // A refunded sale cancels its debt; the original figures stay for the record.
        return $this->status === 'cancelled' ? 0 : $this->amount_owed - $this->amount_paid;
    }
}
