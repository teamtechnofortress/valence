<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Register extends Model
{
    use BelongsToBusiness;

    protected $guarded = [];

    protected $casts = [
        'opened_at' => 'datetime', 'closed_at' => 'datetime', 'opening_float' => 'integer',
        'expected' => 'integer', 'counted' => 'integer', 'variance' => 'integer',
    ];

    /**
     * The open register money moves through; one is opened when the store has none.
     * It starts with what was counted at the last close. Only the very first has no float yet.
     */
    public static function openFor(User $user, ?int $storeId): self
    {
        return DB::transaction(function () use ($user, $storeId) {
            self::lock($storeId);

            // Locking reads, so a register closed a moment ago is not seen as still open.
            return self::where('status', 'open')->where('store_id', $storeId)->latest('id')->lockForUpdate()->first()
                ?? self::create([
                    'store_id' => $storeId,
                    'opened_by' => $user->id,
                    'opened_at' => now(),
                    'opening_float' => self::lastClosed($storeId)?->counted,
                ]);
        });
    }

    /** Everything that changes a store's register takes this first, so changes happen one at a time. */
    public static function lock(?int $storeId): void
    {
        Store::withoutGlobalScope('business')->whereKey($storeId)->lockForUpdate()->value('id');
    }

    public static function lastClosed(?int $storeId): ?self
    {
        return self::where('status', 'closed')->where('store_id', $storeId)->latest('id')->lockForUpdate()->first();
    }

    public function entries(): HasMany
    {
        return $this->hasMany(RegisterEntry::class);
    }

    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by')->withTrashed();
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by')->withTrashed();
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }

    /** @return array{0: string, 1: string} badge class and wording for a closed register's variance */
    public function varianceBadge(): array
    {
        return match (true) {
            $this->variance < 0 => ['bad', 'Short '.money(-$this->variance)],
            $this->variance > 0 => ['plan', 'Over '.money($this->variance)],
            default => ['ok', 'Balanced'],
        };
    }
}
