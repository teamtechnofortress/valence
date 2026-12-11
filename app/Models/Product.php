<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use App\Models\Concerns\RecordsPriceChanges;
use App\Services\BatchStock;
use App\Services\Settings;
use App\Support\BusinessContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Product extends Model
{
    use BelongsToBusiness, SoftDeletes, RecordsPriceChanges;

    protected $guarded = [];

    protected $casts = [
        'cost' => 'integer',
        'selling_price' => 'integer',
        'stock' => 'decimal:3',
        'min_stock_level' => 'decimal:3',
        'allow_bulk_sale' => 'boolean',
        'has_variants' => 'boolean',
        'expiry_date' => 'date',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function bulkPrices(): HasMany
    {
        return $this->hasMany(BulkPrice::class);
    }

    // ---- Scopes -------------------------------------------------------------

    /** Search by name, SKU or barcode — product-level and variant-level. */
    public function scopeSearch(Builder $q, ?string $term): Builder
    {
        $term = trim((string) $term);
        if ($term === '') {
            return $q;
        }

        return $q->where(function (Builder $w) use ($term) {
            $w->where('name', 'like', "%{$term}%")
                ->orWhere('sku', 'like', "%{$term}%")
                ->orWhere('barcode', 'like', "%{$term}%")
                ->orWhereHas('variants', fn (Builder $v) => $v
                    ->where('sku', 'like', "%{$term}%")
                    ->orWhere('barcode', 'like', "%{$term}%"));
        });
    }

    /** Stock at or below the product's minimum (or the business low-stock threshold when none set). */
    public function scopeLowStock(Builder $q): Builder
    {
        $fallback = (int) app(Settings::class)->get(app(BusinessContext::class)->businessId(), 'low_stock_threshold');

        return $q->whereRaw('stock <= CASE WHEN min_stock_level > 0 THEN min_stock_level ELSE ? END', [$fallback]);
    }

    /** Its own expiry date, or a batch still in stock, falls inside the expiry-alert window (default 30 days). */
    public function scopeExpiringSoon(Builder $q): Builder
    {
        $business = app(BusinessContext::class)->businessId();
        $days = (int) app(Settings::class)->get($business, 'expiry_alert_days');
        $batches = app(BatchStock::class)->expiringProductIds($business);

        return $q->where(fn (Builder $w) => $w
            ->where(fn (Builder $d) => $d->whereNotNull('expiry_date')->whereDate('expiry_date', '<=', now()->addDays($days)))
            ->orWhereIn($q->qualifyColumn('id'), $batches));
    }

    // ---- Helpers ------------------------------------------------------------

    /** Trim the trailing zeros Eloquent's decimal cast adds ("10.000" -> "10"). */
    public function displayStock(): string
    {
        $s = rtrim(rtrim((string) $this->stock, '0'), '.');

        return $s === '' ? '0' : $s;
    }

    /** Unique SKU within the business, derived from the name. */
    public static function generateSku(string $name): string
    {
        $base = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', Str::ascii($name)));
        $base = $base !== '' ? substr($base, 0, 6) : 'PRD';

        do {
            $sku = $base.'-'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT);
        } while (static::where('sku', $sku)->withTrashed()->exists());

        return $sku;
    }
}
