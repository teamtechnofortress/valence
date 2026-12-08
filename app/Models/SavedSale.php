<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A cart saved at the till, waiting to be loaded and completed. */
class SavedSale extends Model
{
    use BelongsToBusiness;

    protected $guarded = ['id'];

    protected $casts = ['cart' => 'array', 'total' => 'integer'];

    /** Whoever takes payment sees everyone's; anyone else only their own. */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->hasPermission('sales.complete')) {
            $query->where('user_id', $user->id);
        }
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
