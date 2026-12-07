<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Customer extends Model
{
    use BelongsToBusiness, SoftDeletes;

    public const SALESMAN = 'salesman';

    public const TYPES = ['customer' => 'Customer', 'salesman' => 'Salesman'];

    /** Only wholesale (and walk-in) buyers get the discount; retail pays the company price. */
    public const PRICE_GROUPS = ['wholesale' => 'Wholesale', 'retail' => 'Retail'];

    protected $guarded = [];

    protected $casts = ['store_credit' => 'integer', 'custom' => 'array'];

    protected static function booted(): void
    {
        // Every way of adding a customer (screen, till, import) gets a customer ID.
        static::created(function (Customer $customer) {
            $customer->forceFill(['code' => 'CUS-'.str_pad((string) $customer->id, 6, '0', STR_PAD_LEFT)])->saveQuietly();
        });
    }

    public function isSalesman(): bool
    {
        return $this->type === self::SALESMAN;
    }

    public function isBlocked(): bool
    {
        return $this->status === 'blocked';
    }

    /** Name, phone (typed 0803… or +234803…), email or customer ID. */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);
        if ($term === '') {
            return $query;
        }
        $digits = preg_match('/^[\d\s+\-()]+$/', $term) ? preg_replace('/^(234|0)/', '', preg_replace('/\D/', '', $term)) : '';

        return $query->where(function (Builder $w) use ($term, $digits) {
            $w->where('name', 'like', "%{$term}%")
                ->orWhere('email', 'like', "%{$term}%")
                ->orWhere('code', 'like', "%{$term}%")
                ->orWhere('phone', 'like', "%{$term}%");
            if (strlen($digits) >= 3) {
                $w->orWhere('phone', 'like', "%{$digits}%");
            }
        });
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(CustomerGroup::class, 'group_id');
    }

    /** The salesman who serves this customer. */
    public function salesman(): BelongsTo
    {
        return $this->belongsTo(self::class, 'salesman_id')->withTrashed();
    }

    /** The one ledger of what this customer owes: every screen reads these rows. */
    public function credits(): HasMany
    {
        return $this->hasMany(Credit::class);
    }
}
