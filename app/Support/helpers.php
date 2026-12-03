<?php

use App\Support\Format;

if (! function_exists('money')) {
    /** Format integer kobo as ₦1,234,567.89 */
    function money(int|string|null $minor): string
    {
        return Format::money($minor);
    }
}
if (! function_exists('fmt_date')) {
    function fmt_date($value): string
    {
        return Format::date($value);
    }
}
if (! function_exists('fmt_datetime')) {
    function fmt_datetime($value): string
    {
        return Format::dateTime($value);
    }
}
