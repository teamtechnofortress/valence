<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

class SaleReturnItem extends Model
{
    use BelongsToBusiness;

    protected $guarded = [];

    protected $casts = ['quantity' => 'decimal:3', 'base_units' => 'decimal:3', 'value' => 'integer', 'damaged' => 'boolean'];
}
