<?php

namespace App\Support;

use App\Models\Business;
use App\Services\Settings;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/** Business-aware money / date formatting (defaults: NGN, DD/MM/YYYY, 24h, Africa/Lagos). */
class Format
{
    private static function business(): ?int
    {
        return app(BusinessContext::class)->businessId();
    }

    private static function setting(string $key): mixed
    {
        $id = self::business();

        return $id ? app(Settings::class)->get($id, $key) : app(Settings::class)->definition($key)['default'];
    }

    public static function money(int|string|null $minor): string
    {
        return Money::format($minor, self::setting('currency'));
    }

    public static function date(CarbonInterface|string|null $value): string
    {
        if (! $value) {
            return '—';
        }
        $c = Carbon::parse($value)->setTimezone(self::setting('timezone'));

        return $c->format(config('wholesale.date_formats')[self::setting('date_format')] ?? 'd/m/Y');
    }

    public static function dateTime(CarbonInterface|string|null $value): string
    {
        if (! $value) {
            return '—';
        }
        $c = Carbon::parse($value)->setTimezone(self::setting('timezone'));
        $date = config('wholesale.date_formats')[self::setting('date_format')] ?? 'd/m/Y';
        $time = config('wholesale.time_formats')[self::setting('time_format')] ?? 'H:i';

        return $c->format("$date $time");
    }
}
