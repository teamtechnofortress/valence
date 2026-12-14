<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\User;
use App\Support\Csv;
use App\Support\Money;
use App\Support\Quantity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Brings past sales in from Excel, one row per item line; rows sharing a Sale Number are one sale.
 * These are records only: they move no stock and write no register or credit entries.
 * The whole file is checked first, and nothing is saved if any row is wrong.
 */
class SalesImport
{
    public const REQUIRED = ['sale number', 'date', 'item', 'quantity', 'unit price', 'payments'];

    /** Values that describe the sale rather than the line, so its rows must not disagree. */
    private const PER_SALE = ['date', 'time', 'customer', 'staff', 'subtotal', 'discount', 'tax', 'total', 'payments', 'amount paid', 'status'];

    private array $problems = [];

    public function __construct(private Settings $settings) {}

    /** @return array{count: int, problems: string[]} */
    public function run(User $user, array $header, array $records): array
    {
        $this->problems = [];
        if ($missing = array_diff(self::REQUIRED, $header)) {
            return ['count' => 0, 'problems' => ['The file is missing these columns: '.Str::title(implode(', ', $missing)).'.']];
        }
        if ($records === []) {
            return ['count' => 0, 'problems' => ['The file had no readable rows.']];
        }

        $groups = [];
        foreach ($records as $row) {
            $ref = Csv::unsafe($row['sale number'] ?? '');
            if ($ref === '' || mb_strlen($ref) > 100) {
                $this->problem($row, 'Sale Number is empty or longer than 100 characters.');

                continue;
            }
            $groups[mb_strtoupper($ref)][] = $row;
        }

        $sales = [];
        foreach ($groups as $ref => $rows) {
            $sales[] = $this->read($user, (string) $ref, $rows);
        }

        if ($this->problems) {
            return ['count' => 0, 'problems' => $this->problems];
        }

        DB::transaction(function () use ($user, $sales) {
            foreach ($sales as $sale) {
                $this->save($user, $sale);
            }
        });

        ActivityLogger::log('create', 'Sales', 'Imported '.count($sales).' historical sale(s) from Excel', $user);

        return ['count' => count($sales), 'problems' => []];
    }

    /** Check one sale's rows; returns what to save. */
    private function read(User $user, string $ref, array $rows): array
    {
        $first = $rows[0];
        $zone = $this->settings->get($user->business_id, 'timezone');

        foreach (array_slice($rows, 1) as $row) {
            foreach (self::PER_SALE as $key) {
                $value = trim((string) ($row[$key] ?? ''));
                if ($value !== '' && $value !== trim((string) ($first[$key] ?? ''))) {
                    $this->problem($row, Str::title($key)." differs from row {$first['_line']} of the same sale.");
                }
            }
        }

        if (Sale::where('external_ref', $ref)->orWhere('number', $ref)->exists()) {
            $this->problem($first, "Sale {$ref} is already in Sales History.");
        }

        $status = mb_strtolower(trim((string) ($first['status'] ?? '')));
        if ($status !== '' && $status !== 'completed') {
            $this->problem($first, 'Only completed sales can be imported.');
        }

        $monthFirst = $this->settings->get($user->business_id, 'date_format') === 'MM/DD/YYYY';
        $date = Csv::date($first['date'] ?? null, $monthFirst);
        $time = trim((string) ($first['time'] ?? '')) ?: '12:00';
        $clock = preg_match('/^(\d{1,2}):(\d{2})(?:\s*([AaPp][Mm]))?$/', $time, $m)
            && (int) $m[1] <= (isset($m[3]) ? 12 : 23) && (int) $m[2] <= 59;
        $soldAt = null;
        if (! $date) {
            $this->problem($first, 'Date is not a valid date.');
        } elseif (! $clock) {
            $this->problem($first, "Time “{$time}” is not a valid time.");
        } else {
            $soldAt = Carbon::parse("$date $time", $zone)->utc();
            if ($soldAt->copy()->setTimezone($zone)->toDateString() > Carbon::now($zone)->toDateString()) {
                $this->problem($first, 'A sale cannot be dated in the future.');
            }
        }

        $lines = array_map(fn ($row) => $this->line($row), $rows);
        $subtotal = array_sum(array_column($lines, 'line_total'));

        $discount = $this->money($first, 'discount') ?? 0;
        $tax = $this->money($first, 'tax') ?? 0;
        $givenSubtotal = $this->money($first, 'subtotal');
        if ($givenSubtotal !== null && $givenSubtotal !== $subtotal) {
            $this->problem($first, 'Subtotal does not equal the sum of its lines ('.Money::toInput($subtotal).').');
        }
        if ($discount > $subtotal) {
            $this->problem($first, 'Discount is more than the subtotal.');
        }
        $net = $subtotal - $discount;
        $total = $this->money($first, 'total') ?? $net + $tax;
        if ($total !== $net + $tax && $total !== $net) {
            $this->problem($first, 'Total does not match subtotal, discount and tax.');
        }
        if ($total <= 0) {
            $this->problem($first, 'Total must be above zero.');
        }

        $payments = $this->paymentCell($first, $total);
        $paid = $this->money($first, 'amount paid');
        if ($paid !== null && $paid !== $total) {
            $this->problem($first, 'Only fully paid sales can be imported; record unpaid balances under Credit Sales & Debts.');
        }

        $customer = Csv::unsafe($first['customer'] ?? '');
        if (mb_strlen($customer) > 150) {
            $this->problem($first, 'Customer name is longer than 150 characters.');
        }

        return [
            'ref' => $ref,
            'sold_at' => $soldAt,
            'customer' => in_array(mb_strtolower($customer), ['', 'walk-in customer'], true) ? null : $customer,
            'staff' => Str::limit(Csv::unsafe($first['staff'] ?? ''), 150, ''),
            'lines' => $lines,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'tax' => $tax,
            'tax_mode' => $tax > 0 && $total === $net ? 'inclusive' : 'exclusive',
            'total' => $total,
            'payments' => $payments,
        ];
    }

    private function line(array $row): array
    {
        $name = Csv::unsafe($row['item'] ?? '');
        if ($name === '' || mb_strlen($name) > 191) {
            $this->problem($row, 'Item is empty or longer than 191 characters.');
        }

        $qty = Quantity::normalize($row['quantity'] ?? null);
        if ($qty === null || ! preg_match('/^\d{1,7}(\.\d{1,3})?$/', $qty) || (float) $qty <= 0) {
            $this->problem($row, 'Quantity must be above zero, with at most 3 decimal places.');
            $qty = '0';
        }

        $price = $this->money($row, 'unit price');
        if ($price === null) {
            $this->problem($row, 'Unit Price is empty.');
        }

        $per = trim((string) ($row['units per'] ?? '')) ?: '1';
        if (! preg_match('/^\d{1,6}$/', $per) || (int) $per < 1) {
            $this->problem($row, 'Units Per must be a whole number of 1 or more.');
            $per = '1';
        }

        $milli = (int) round((float) $qty * 1000);
        if ((float) $price * $milli > 1e15) { // about ₦10bn on one line: a typing mistake, and past it the sums overflow
            $this->problem($row, 'Quantity × Unit Price is too large.');
            $milli = 0;
        }
        $lineTotal = intdiv((int) $price * $milli + 500, 1000);
        $given = $this->money($row, 'line total');
        if ($given !== null && $given !== $lineTotal) {
            $this->problem($row, 'Line Total does not equal Quantity × Unit Price ('.Money::toInput($lineTotal).').');
        }

        // Link to the catalogue by SKU when we can, so later reports group it correctly.
        $sku = Csv::unsafe($row['sku'] ?? '');
        $variant = $sku === '' ? null : ProductVariant::where('sku', $sku)->first();
        $product = $variant?->product()->withTrashed()->first()
            ?? ($sku === '' ? null : Product::withTrashed()->where('sku', $sku)->first());

        return [
            'product_id' => $product?->id,
            'product_variant_id' => $variant?->id,
            'name' => $name,
            'quantity' => $qty,
            'bulk_unit' => Str::limit(Csv::unsafe($row['bulk unit'] ?? ''), 50, '') ?: null,
            'units_per_bulk' => (int) $per,
            'base_units' => number_format($milli * (int) $per / 1000, 3, '.', ''),
            'list_price' => (int) $price,
            'unit_price' => (int) $price,
            'unit_cost' => (int) ($variant?->cost ?? $product?->cost ?? 0) * (int) $per,
            'line_total' => $lineTotal,
        ];
    }

    /** "Cash", or "Card:300.00|Cash:70.00" which must add up to the total. */
    private function paymentCell(array $row, int $total): array
    {
        $cell = Csv::unsafe($row['payments'] ?? '');
        if ($cell === '') {
            $this->problem($row, 'Payments is empty. Give a method, e.g. Cash.');

            return [];
        }

        $parts = explode('|', $cell);
        $payments = [];
        foreach ($parts as $part) {
            [$method, $amount] = array_pad(explode(':', $part, 2), 2, null);
            $method = trim($method);
            if ($amount === null && count($parts) === 1) {
                $kobo = $total;
            } else {
                $number = Quantity::normalize($amount);
                $kobo = $number === null ? 0 : Money::parse($number);
            }
            if ($method === '' || mb_strlen($method) > 60 || in_array($method, [Checkout::SPLIT, Checkout::CREDIT, Checkout::STORE_CREDIT], true) || $kobo <= 0) {
                $this->problem($row, "Payments “{$cell}” should look like Cash, or Card:300|Cash:70.");

                return [];
            }
            $payments[] = ['method' => $method, 'amount' => $kobo];
        }

        if (array_sum(array_column($payments, 'amount')) !== $total) {
            $this->problem($row, 'Payments do not add up to the total ('.Money::toInput($total).').');
        }

        return $payments;
    }

    /** A money cell in kobo; null when blank. */
    private function money(array $row, string $key): ?int
    {
        $value = trim((string) ($row[$key] ?? ''));
        if ($value === '') {
            return null;
        }
        $number = Quantity::normalize($value);
        if ($number === null || ! preg_match('/^\d{1,12}(\.\d{1,2})?$/', $number)) {
            $this->problem($row, Str::title($key)." “{$value}” is not a valid amount.");

            return null;
        }

        return Money::parse($number);
    }

    private function save(User $user, array $data): void
    {
        $customer = null;
        if ($data['customer'] !== null) {
            $customer = Customer::whereRaw('LOWER(name) = ?', [mb_strtolower($data['customer'])])->first()
                ?? Customer::create(['name' => $data['customer'], 'type' => Customer::SALESMAN, 'status' => 'active']);
        }

        $sale = Sale::create([
            'store_id' => $user->store()?->id,
            'customer_id' => $customer?->id,
            'user_id' => $user->id,
            'client_token' => 'import-'.Str::uuid(),
            'source' => 'import',
            'external_ref' => $data['ref'],
            'sold_at' => $data['sold_at'],
            'is_backdated' => true,
            'subtotal' => $data['subtotal'],
            'discount' => $data['discount'],
            'tax' => $data['tax'],
            'tax_mode' => $data['tax_mode'],
            'total' => $data['total'],
            'amount_paid' => $data['total'],
            'amount_tendered' => $data['total'],
            'payment_status' => 'paid',
            'note' => 'Imported from Excel. Original number: '.$data['ref'].($data['staff'] !== '' ? '. Original staff: '.$data['staff'] : ''),
        ]);
        // A separate series, so an imported number can never collide with one the till will issue.
        $sale->update(['number' => 'SALE-IMP-'.str_pad((string) $sale->id, 6, '0', STR_PAD_LEFT)]);

        foreach ($data['lines'] as $line) {
            $sale->items()->create($line);
        }
        foreach ($data['payments'] as $payment) {
            $sale->payments()->create($payment + ['user_id' => $user->id]);
        }
    }

    private function problem(array $row, string $message): void
    {
        $this->problems[] = "Row {$row['_line']}: {$message}";
    }
}
