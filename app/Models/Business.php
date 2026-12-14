<?php

namespace App\Models;

use App\Services\Settings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class Business extends Model
{
    protected $guarded = [];

    // Unscoped on purpose: Business is the tenant root, so relations are explicit.
    /** The company logo shown on invoices and other printed documents, if one was uploaded. */
    public function logoUrl(): ?string
    {
        $path = app(Settings::class)->getRaw($this, 'business_logo');

        return $path && is_file(public_path(ltrim($path, '/'))) ? $path : null;
    }

    /** The logo as a data address, for pages turned into PDF (which cannot fetch it from the web). */
    public function logoData(): ?string
    {
        $path = $this->logoUrl();
        if (! $path) {
            return null;
        }
        $file = public_path(ltrim($path, '/'));
        $mime = @mime_content_type($file) ?: 'image/png';

        return 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($file));
    }

    /** Single-store build: every business has exactly one store. */
    public function store(): HasOne
    {
        return $this->hasOne(Store::class)->withoutGlobalScope('business');
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class)->withoutGlobalScope('business');
    }

    public function roles(): HasMany
    {
        return $this->hasMany(Role::class)->withoutGlobalScope('business');
    }

    public function taxRates(): HasMany
    {
        return $this->hasMany(TaxRate::class)->withoutGlobalScope('business');
    }

    public static function generateCode(): string
    {
        do {
            $code = config('wholesale.business_code_prefix').'-'.strtoupper(Str::random(8));
        } while (static::where('code', $code)->exists());

        return $code;
    }
}
