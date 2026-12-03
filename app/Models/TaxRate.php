<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

class TaxRate extends Model
{
    use BelongsToBusiness;

    protected $guarded = [];

    protected $casts = ['rate' => 'decimal:3', 'is_default' => 'boolean', 'is_active' => 'boolean'];
}
