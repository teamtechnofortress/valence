<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

class SupplyItem extends Model
{
    use BelongsToBusiness;

    protected $guarded = [];

    protected $casts = ['quantity' => 'decimal:3', 'base_units' => 'decimal:3', 'units_per_bulk' => 'integer',
        'unit_cost' => 'integer', 'line_total' => 'integer', 'expiry_date' => 'date'];
}
