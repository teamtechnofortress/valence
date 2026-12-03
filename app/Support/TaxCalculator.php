<?php

namespace App\Support;

/**
 * Tax maths in integer kobo (spec Section 21). The rate is ALWAYS passed in from the
 * business's tax records — there is no rate constant in this class.
 *
 *   Exclusive: ₦100,000 + 7.5% => tax ₦7,500, total ₦107,500
 *   Inclusive: ₦107,500 @ 7.5% => contains ₦7,500 tax, net ₦100,000
 *
 * Rate is a percent string/number with up to 3 decimals; rounding is half-up.
 */
class TaxCalculator
{
    /** percent -> thousandths of a percent as int (7.5 => 7500) */
    private static function milli(string|int|float $ratePercent): int
    {
        return (int) round(((float) $ratePercent) * 1000);
    }

    private static function divRound(int $num, int $den): int
    {
        return intdiv(2 * $num + $den, 2 * $den); // half-up for non-negative values
    }

    /** Tax to add on a net amount (exclusive mode). */
    public static function exclusiveTax(int $netMinor, string|int|float $ratePercent): int
    {
        return self::divRound($netMinor * self::milli($ratePercent), 100_000);
    }

    /** Tax portion extracted from a gross amount (inclusive mode). */
    public static function inclusiveTax(int $grossMinor, string|int|float $ratePercent): int
    {
        $m = self::milli($ratePercent);
        $net = self::divRound($grossMinor * 100_000, 100_000 + $m);

        return $grossMinor - $net;
    }

    /** @return array{net:int, tax:int, total:int} */
    public static function compute(int $amountMinor, string|int|float $ratePercent, string $mode): array
    {
        if ($mode === 'inclusive') {
            $tax = self::inclusiveTax($amountMinor, $ratePercent);

            return ['net' => $amountMinor - $tax, 'tax' => $tax, 'total' => $amountMinor];
        }
        $tax = self::exclusiveTax($amountMinor, $ratePercent);

        return ['net' => $amountMinor, 'tax' => $tax, 'total' => $amountMinor + $tax];
    }
}
