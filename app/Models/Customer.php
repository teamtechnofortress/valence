<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Customer extends Model
{
    use BelongsToBusiness, SoftDeletes;

    public const SALESMAN = 'salesman';

    protected $guarded = [];

    protected $casts = ['store_credit' => 'integer'];

    public function isSalesman(): bool
    {
        return $this->type === self::SALESMAN;
    }
}
