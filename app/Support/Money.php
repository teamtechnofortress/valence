<?php

namespace App\Support;

/**
 * Money is integer minor units (kobo) end to end — never float (spec Section 2).
 * Display: ₦1,234,567.89 (Section 1).
 */
class Money
{
    /** Currency symbols. NGN is the only supported currency in this build (Section 1). */
    private const SYMBOLS = ['NGN' => '₦'];

    public static function symbol(string $currency = 'NGN'): string
    {
        return self::SYMBOLS[$currency] ?? $currency.' ';
    }

    public static function format(int|string|null $minor, string $currency = 'NGN'): string
    {
        $minor = (int) $minor;
        $negative = $minor < 0;
        $abs = abs($minor);
        $whole = intdiv($abs, 100);
        $frac = str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);

        return ($negative ? '-' : '').self::symbol($currency).number_format($whole, 0, '.', ',').'.'.$frac;
    }

    /** Parse "1,234.50" / "₦1,234.5" into kobo without touching floats. */
    public static function parse(string|int|float|null $input): int
    {
        $s = preg_replace('/[^0-9.\-]/', '', (string) $input);
        if ($s === '' || $s === '-' || $s === '.') {
            return 0;
        }
        $negative = str_starts_with($s, '-');
        $s = ltrim($s, '-');
        [$whole, $frac] = array_pad(explode('.', $s, 2), 2, '');
        $frac = substr(str_pad($frac, 2, '0'), 0, 2);
        $minor = ((int) ($whole === '' ? 0 : $whole)) * 100 + (int) $frac;

        return $negative ? -$minor : $minor;
    }

    /** A typed amount in kobo; null (never a silent 0) when it is not a clean non-negative figure. */
    public static function fromInput(mixed $input): ?int
    {
        $number = Quantity::normalize($input);

        return $number !== null && preg_match('/^\d{1,12}(\.\d{1,2})?$/', $number) ? self::parse($number) : null;
    }

    /** kobo -> "1234.50" for form inputs. */
    public static function toInput(int|string|null $minor): string
    {
        $minor = (int) $minor;

        return ($minor < 0 ? '-' : '').intdiv(abs($minor), 100).'.'.str_pad((string) (abs($minor) % 100), 2, '0', STR_PAD_LEFT);
    }
}
