<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Who the shop buys from. */
class Supplier extends Model
{
    use BelongsToBusiness, SoftDeletes;

    protected $guarded = [];

    /** Name, contact person, email or phone (typed 0803… or +234803…). */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);
        if ($term === '') {
            return $query;
        }
        $digits = preg_match('/^[\d\s+\-()]+$/', $term) ? preg_replace('/^(234|0)/', '', preg_replace('/\D/', '', $term)) : '';

        return $query->where(function (Builder $w) use ($term, $digits) {
            $w->where('name', 'like', "%{$term}%")
                ->orWhere('contact_person', 'like', "%{$term}%")
                ->orWhere('email', 'like', "%{$term}%")
                ->orWhere('phone', 'like', "%{$term}%");
            if (strlen($digits) >= 3) {
                $w->orWhere('phone', 'like', "%{$digits}%");
            }
        });
    }
}
