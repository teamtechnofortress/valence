<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CrateType extends Model
{
    use BelongsToBusiness;

    protected $guarded = [];

    protected $casts = ['deposit_value' => 'integer'];

    public function entries(): HasMany
    {
        return $this->hasMany(CrateEntry::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
