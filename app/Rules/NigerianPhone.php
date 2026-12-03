<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Nigerian mobile numbers: 080… / 0903… or +234 80… (spec Section 1). Stored as +234XXXXXXXXXX. */
class NigerianPhone implements ValidationRule
{
    public static function normalize(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $digits = preg_replace('/[\s\-().]/', '', $value);
        if (preg_match('/^(?:\+?234|0)([789][01]\d{8})$/', $digits, $m)) {
            return '+234'.$m[1];
        }

        return null;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (self::normalize((string) $value) === null) {
            $fail('The :attribute must be a valid Nigerian phone number, e.g. 0803 123 4567 or +234 803 123 4567.');
        }
    }
}
