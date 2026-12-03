<?php

namespace App\Support;

use Closure;

/** Strict reading of typed or imported numbers, so bad input is reported instead of becoming 0. */
class Quantity
{
    /** "1,200", "₦1,500.50" -> plain digits; null when it is not a non-negative number. */
    public static function normalize(mixed $value): ?string
    {
        $s = trim(str_replace('₦', '', (string) $value));

        return preg_match('/^(\d{1,3}(,\d{3})+|\d+)(\.\d+)?$/', $s) ? str_replace(',', '', $s) : null;
    }

    /** Validation rule: blank is left to `nullable`/`required`; anything else must be a number. */
    public static function rule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            if (trim((string) $value) !== '' && self::normalize($value) === null) {
                $fail("“{$value}” is not a valid number.");
            }
        };
    }
}
