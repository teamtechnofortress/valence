<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PriceChange extends Model
{
    use BelongsToBusiness;

    protected $guarded = [];

    protected $casts = ['old_cost' => 'integer', 'new_cost' => 'integer', 'old_price' => 'integer', 'new_price' => 'integer'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
