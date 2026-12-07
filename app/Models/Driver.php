<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Someone who takes drinks out: the salesman on a truck. A name on a list, not a login. */
class Driver extends Model
{
    use BelongsToBusiness;

    protected $guarded = [];

    protected $casts = ['is_active' => 'boolean'];

    public function label(): string
    {
        return $this->name.($this->vehicle ? " — {$this->vehicle}" : '');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }
}
