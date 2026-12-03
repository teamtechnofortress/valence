<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

class Register extends Model
{
    use BelongsToBusiness;

    protected $guarded = [];

    /** The open register money moves through; one is opened when the store has none. */
    public static function openFor(User $user, ?int $storeId): self
    {
        return self::where('status', 'open')->where('store_id', $storeId)->latest('id')->first()
            ?? self::create(['store_id' => $storeId, 'opened_by' => $user->id, 'opened_at' => now()]);
    }
}
