<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/** A cart saved at the till, waiting to be loaded and completed. */
class SavedSale extends Model
{
    use BelongsToBusiness;

    protected $guarded = ['id'];

    protected $casts = ['cart' => 'array', 'total' => 'integer'];

    protected static function booted(): void
    {
        static::creating(function (SavedSale $saved): void {
            $saved->code ??= self::newCode($saved->business_id);
        });
    }

    /** A short code to read out or type at the till. Letters and digits that look alike are left out. */
    public static function newCode(int $businessId): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        do {
            $code = 'PS-';
            for ($i = 0; $i < 5; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (DB::table('saved_sales')->where('business_id', $businessId)->where('code', $code)->exists());

        return $code;
    }

    /** Typed codes forgive case, spaces and a missing "PS-". */
    public function scopeWithCode(Builder $query, string $typed): void
    {
        $code = preg_replace('/^PS/', '', preg_replace('/[^A-Z0-9]/', '', strtoupper($typed)));
        $query->where('code', 'PS-'.$code);
    }

    /** Whoever takes payment sees everyone's; anyone else only their own. */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->hasPermission('sales.complete')) {
            $query->where('user_id', $user->id);
        }
    }

    /** What the till needs to put this cart back on screen. */
    public function forTill(): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'total' => $this->total,
            'by' => $this->user->name,
            'at' => fmt_datetime($this->updated_at),
            'customer' => $this->customer?->only('id', 'name', 'phone', 'status', 'type', 'price_group', 'store_credit'),
            'cart' => $this->cart,
        ];
    }

    /** Quantities added up, as the till counts them. */
    public function itemCount(): float
    {
        return round(array_sum(array_map(fn ($i) => (float) str_replace(',', '', (string) $i['qty']), $this->cart['items'])), 3);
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
