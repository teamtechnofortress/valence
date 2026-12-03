<?php

namespace Tests\Unit;

use App\Rules\NigerianPhone;
use App\Support\Money;
use App\Support\TaxCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Section 1 (NGN formatting, phone) and Section 21 (tax maths) — pure logic, no app. */
class MoneyAndTaxTest extends TestCase
{
    public function test_money_formats_as_naira_with_two_decimals(): void
    {
        $this->assertSame('₦1,234,567.89', Money::format(123456789));
        $this->assertSame('₦0.00', Money::format(0));
        $this->assertSame('₦450.00', Money::format(45000));
        $this->assertSame('-₦5.05', Money::format(-505));
    }

    public function test_money_parse_never_uses_floats(): void
    {
        $this->assertSame(123450, Money::parse('1,234.5'));
        $this->assertSame(100000, Money::parse('₦1,000'));
        $this->assertSame(1, Money::parse('0.01'));
        $this->assertSame(29, Money::parse('0.29'));   // classic float trap (0.29*100 = 28.999…)
        $this->assertSame('1234.50', Money::toInput(123450));
    }

    public function test_tax_exclusive_example_from_section_21(): void
    {
        // ₦100,000 + 7.5% = ₦107,500
        $r = TaxCalculator::compute(10_000_000, '7.5', 'exclusive');
        $this->assertSame(['net' => 10_000_000, 'tax' => 750_000, 'total' => 10_750_000], $r);
    }

    public function test_tax_inclusive_example_from_section_21(): void
    {
        // a ₦107,500 price at 7.5% contains ₦7,500 tax
        $r = TaxCalculator::compute(10_750_000, '7.5', 'inclusive');
        $this->assertSame(['net' => 10_000_000, 'tax' => 750_000, 'total' => 10_750_000], $r);
    }

    public function test_rate_is_an_input_not_a_constant(): void
    {
        $this->assertSame(1_250_000, TaxCalculator::exclusiveTax(10_000_000, '12.5'));
        $this->assertSame(0, TaxCalculator::exclusiveTax(10_000_000, '0'));
        $this->assertSame(1_500, TaxCalculator::inclusiveTax(13_500, '12.5'));
    }

    #[DataProvider('rounding')]
    public function test_rounding_is_half_up_in_kobo(int $net, int $expectedTax): void
    {
        $this->assertSame($expectedTax, TaxCalculator::exclusiveTax($net, '7.5'));
    }

    public static function rounding(): array
    {
        return [[1000, 75], [1001, 75], [1005, 75], [1007, 76], [1, 0], [7, 1]]; // 0.525 -> 1 (half-up)
    }

    #[DataProvider('phones')]
    public function test_nigerian_phone_normalisation(?string $in, ?string $out): void
    {
        $this->assertSame($out, NigerianPhone::normalize($in));
    }

    public static function phones(): array
    {
        return [
            ['08031234567', '+2348031234567'], ['0803 123 4567', '+2348031234567'],
            ['+234 803 123 4567', '+2348031234567'], ['2348031234567', '+2348031234567'],
            ['0903-123-4567', '+2349031234567'], ['0123456789', null], ['12345', null], ['+1 555 123 4567', null], ['', null], [null, null],
        ];
    }
}
