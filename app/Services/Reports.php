<?php

namespace App\Services;

use App\Models\Credit;
use App\Models\CreditPayment;
use App\Models\DamagedStock;
use App\Models\Delivery;
use App\Models\Expense;
use App\Models\Payment;
use App\Models\Purchase;
use App\Models\Refund;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\User;
use App\Services\Concerns\PeopleReports;
use App\Services\Concerns\SalesmenReport;
use App\Services\Concerns\StockReports;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The reports (spec Section 13, plus the client's Salesmen Report); there is no Tax Report. Each one returns cards and
 * tables of plain values, so the screen, Print, PDF and Excel can never show different figures.
 *
 * The rules, used by every report:
 *  - A sale belongs to the day it was sold. Returns and refunds come off the day they happen (see SaleDays).
 *  - A sale cancelled the day it was made is left out. Standalone debts are never sales, revenue or profit.
 *  - Damaged stock, at cost, comes off profit on the day it was damaged.
 *  - Revenue is what the kept goods were charged, without VAT. Cost of goods is quantity kept × cost price.
 *  - Money received belongs to the day it changed hands. Store credit is not money.
 *  - Money is integer kobo; days are the business's own, not UTC.
 */
class Reports
{
    use PeopleReports, SalesmenReport, StockReports;

    public const LIST = [
        'daily' => ['Daily Report', 'Sales, money received, expenses and profit for the day.'],
        'sales' => ['Sales Report', 'Totals, payment methods, credit still owed and top products.'],
        'expenses' => ['Expenses Report', 'Expenses by category, store and period.'],
        'financial' => ['Financial Report (Profit & Loss)', 'Revenue, cost of goods, gross profit, expenses and net profit.'],
        'salesmen' => ['Salesmen Report', 'Products and quantities each salesman bought, how they paid and what they owe.'],
        'customers' => ['Customer Report', 'What each customer bought and what they owe.'],
        'products' => ['Products Report', 'Quantities, revenue and profit per product.'],
        'inventory' => ['Inventory Report', 'Stock on hand, its value at cost, low stock and movements.'],
        'damaged' => ['Damaged Products Report', 'Damaged drinks, the value lost, and damaged crates.'],
        'staff' => ['Staff Performance Report', 'Sales and transactions per team member.'],
        'purchases' => ['Purchases Report', 'Purchases by supplier, period and payment status.'],
        'discounts' => ['Discounts Report', 'Discounts given off the company price, by customer and by sale.'],
    ];

    public const PAYMENT_STATUSES = ['paid' => 'Paid', 'partial' => 'Part paid', 'unpaid' => 'Unpaid'];

    private string $zone;

    public function __construct(private Settings $settings, private Expenses $expenses) {}

    public function today(int $businessId): string
    {
        return $this->expenses->today($businessId);
    }

    /**
     * @param  array{from: string, to: string, status?: ?string, method?: ?string, category?: ?string}  $filters
     * @return array{cards: array, tables: array, notes: array}
     */
    public function build(string $report, User $user, array $filters): array
    {
        $this->zone = $this->settings->get($user->business_id, 'timezone');

        $filters += ['status' => null, 'method' => null, 'category' => null, 'supplier' => null, 'salesman' => null];

        return match ($report) {
            'daily' => $this->daily($user, $filters),
            'sales' => $this->salesReport($user, $filters),
            'expenses' => $this->expensesReport($user, $filters),
            'discounts' => $this->discountsReport($user, $filters),
            'financial' => $this->financial($user, $filters),
            'salesmen' => $this->salesmenReport($user, $filters),
            'customers' => $this->customersReport($user, $filters),
            'products' => $this->productsReport($user, $filters),
            'inventory' => $this->inventoryReport($user, $filters),
            'damaged' => $this->damagedReport($user, $filters),
            'staff' => $this->staffReport($user, $filters),
            'purchases' => $this->purchasesReport($user, $filters),
        };
    }

    // ---- Daily ---------------------------------------------------------------

    private function daily(User $user, array $f): array
    {
        $sales = $this->sales($user, $f);
        $money = $this->money($user, $f);
        $expenses = $this->expenses->query($f['from'], $f['to'])->get();
        $byCategory = $this->expenses->byCategory($f['from'], $f['to']);

        $sum = $this->sum($sales);
        $spent = (int) $expenses->sum('amount');
        $damaged = $this->damages($f);
        $lost = (int) $damaged->sum('value');
        $received = (int) $money->sum(fn ($m) => $m['sales'] + $m['debts'] - $m['back']);

        $days = [];
        foreach ($sales as $s) {
            $days[$s['day']]['sales'][] = $s;
        }
        foreach ($money as $m) {
            $days[$m['day']]['money'][] = $m['sales'] + $m['debts'] - $m['back'];
        }
        foreach ($expenses as $e) {
            $days[$e->expense_date->toDateString()]['spent'][] = $e->amount;
        }
        foreach ($damaged as $d) {
            $days[$d->damaged_on->toDateString()]['lost'][] = $d->value;
        }
        ksort($days);
        $dayRows = [];
        foreach ($days as $day => $d) {
            $s = $this->sum(collect($d['sales'] ?? []));
            $out = array_sum($d['spent'] ?? []);
            $broken = array_sum($d['lost'] ?? []);
            $dayRows[] = [$this->date($day), $s['net'], $s['count'], array_sum($d['money'] ?? []), $s['profit'], $out, $broken, $s['profit'] - $out - $broken];
        }

        $methods = $money->groupBy('method')->map(fn (Collection $rows, $method) => [
            $method, (int) $rows->sum('sales'), (int) $rows->sum('debts'), (int) $rows->sum('back'),
            (int) $rows->sum(fn ($m) => $m['sales'] + $m['debts'] - $m['back']),
        ])->sortByDesc(4)->values()->all();

        return [
            'cards' => [
                $this->card('Sales', $sum['net'], note: 'VAT included, less returns'),
                $this->card('Transactions', $sum['count'], 'int'),
                $this->card('Money received', $received, note: 'Sales and debts, less money handed back'),
                $this->card('Sold on credit, still owed', $sum['owing']),
                $this->card('Expenses', $spent),
                $this->card('Gross profit', $sum['profit']),
                $this->card('Damaged stock', $lost, note: 'At cost'),
                $this->card('Net profit', $sum['profit'] - $spent - $lost, note: 'After expenses and damaged stock'),
            ],
            'tables' => [
                $this->table('Payments by method', ['Method' => 'text', 'From sales' => 'money', 'Debts paid' => 'money', 'Handed back' => 'money', 'Received' => 'money'],
                    $methods, $methods ? $this->foot($methods, 'Total', [1, 2, 3, 4]) : null, 'No money changed hands.'),
                $this->table('Expenses by category', ['Category' => 'text', 'Records' => 'int', 'Total' => 'money'],
                    $categories = $byCategory->map(fn ($c) => [$c->category, $c->records, $c->total])->all(),
                    $categories ? $this->foot($categories, 'Total', [1, 2]) : null, 'No expenses.'),
                $this->table('Day by day', ['Date' => 'text', 'Sales' => 'money', 'Transactions' => 'int', 'Money received' => 'money', 'Gross profit' => 'money', 'Expenses' => 'money', 'Damaged stock' => 'money', 'Net profit' => 'money'],
                    $dayRows, $dayRows ? $this->foot($dayRows, 'Total', [1, 2, 3, 4, 5, 6, 7]) : null, 'Nothing happened in these dates.'),
            ],
            'notes' => $this->costNotes($sales),
        ];
    }

    // ---- Sales ---------------------------------------------------------------

    private function salesReport(User $user, array $f): array
    {
        $sales = $this->sales($user, $f);
        $sum = $this->sum($sales);
        $kept = $sales->where('counts', true);
        $shipped = Delivery::whereIn('sale_id', $kept->pluck('id'))->count();

        $methods = [];
        foreach ($kept as $s) {
            foreach ($s['paidBy'] as $method => $amount) {
                $methods[$method] ??= [$method, 0, 0];
                $methods[$method][1] += $amount;
                $methods[$method][2] += $amount === 0 ? 0 : 1;
            }
        }
        $methods = collect($methods)->filter(fn ($m) => $m[1] !== 0)->sortByDesc(1)->values()->all();
        // A split sale counts under each of its methods, so this column is not added up.
        $methodFoot = $methods ? ['Total received', array_sum(array_column($methods, 1)), null] : null;

        $products = $this->products($sales);
        $top = array_slice($products, 0, 10);
        $rows = array_map(fn ($p, $i) => [$i + 1, $p['name'], $p['revenue'], $p['units'], $p['unit']], $top, array_keys($top));
        if ($rest = array_slice($products, 10)) {
            $rows[] = [null, 'All other items ('.count($rest).')', array_sum(array_column($rest, 'revenue')), null, null];
        }

        $byDay = $sales->groupBy('day')->sortKeys()->map(function (Collection $rows, $day) {
            $s = $this->sum($rows);

            return [$this->date($day), $s['count'], $s['gross'], $s['deducted'], $s['net'], $s['received'], $s['owing']];
        })->values()->all();

        $detail = $sales->sortBy([['at', 'asc'], ['id', 'asc']])->map(fn ($s) => [
            $s['number'], $this->date($s['day']), $s['customer'], $s['state'], $s['gross'], $s['deducted'], $s['net'],
            $s['tax'], $s['revenue'], $s['cost'], $s['profit'], $s['received'], $s['owing'],
        ])->values()->all();

        return [
            'cards' => [
                $this->card('Total sales (gross)', $sum['gross'], note: 'Before returns and refunds'),
                $this->card('Net sales (cash received)', $sum['received'], note: 'Paid so far on these sales'),
                $this->card('Credit outstanding', $sum['owing'], note: 'Still owed on these sales'),
                $this->card('Total transactions', $sum['count'], 'int'),
                $this->card('Average sale', $sum['count'] ? intdiv($sum['net'] + intdiv($sum['count'], 2), $sum['count']) : 0),
                $this->card('Total discount', $sum['discount']),
                $this->card('Tax collected', $sum['tax'], note: 'VAT on what was kept'),
                $this->card('Refunds and returns', $sum['deducted']),
                $this->card('Total profit', $sum['profit'], note: 'Without VAT, less cost of goods'),
                $this->card('Shipping (pass-through)', 0, note: $shipped.' shipped; no delivery fee is charged'),
            ],
            'tables' => [
                $this->table('Payment method breakdown', ['Method' => 'text', 'Amount' => 'money', 'Transactions' => 'int'],
                    $methods, $methodFoot, 'Nothing has been paid.'),
                $this->table('Top selling products', ['Rank' => 'text', 'Product' => 'text', 'Revenue' => 'money', 'Units' => 'number', 'Unit' => 'text'],
                    $rows, $rows ? [null, 'Total', array_sum(array_column($products, 'revenue')), null, null] : null, 'Nothing sold.'),
                $this->table('Sales by day', ['Date' => 'text', 'Transactions' => 'int', 'Gross' => 'money', 'Refunds and returns' => 'money', 'Total sales' => 'money', 'Cash received' => 'money', 'Still owed' => 'money'],
                    $byDay, $byDay ? $this->foot($byDay, 'Total', [1, 2, 3, 4, 5, 6]) : null, 'No sales in these dates.'),
                // Excel only: one line per sale, to check the totals against.
                $this->table('Each sale', ['Sale' => 'text', 'Date' => 'text', 'Customer' => 'text', 'Status' => 'text', 'Gross' => 'money', 'Refunds and returns' => 'money',
                    'Total' => 'money', 'VAT' => 'money', 'Revenue' => 'money', 'Cost of goods' => 'money', 'Profit' => 'money', 'Cash received' => 'money', 'Still owed' => 'money'],
                    $detail, $detail ? $this->foot($detail, 'Total', [4, 5, 6, 7, 8, 9, 10, 11, 12]) : null, 'No sales.', excelOnly: true),
            ],
            'notes' => array_merge(
                $f['method'] ? ["Showing sales paid at least partly by {$f['method']}. The figures cover the whole of each such sale."] : [],
                $this->costNotes($sales),
            ),
        ];
    }

    // ---- Discounts -----------------------------------------------------------

    /** The client's month-end column: what was given off the company price. */
    private function discountsReport(User $user, array $f): array
    {
        $sales = $this->sales($user, $f);
        $given = $sales->filter(fn ($s) => $s['discount'] !== 0); // a later return takes its share back
        $count = $given->where('counts', true)->count();
        $staff = User::withTrashed()->pluck('name', 'id');
        $percent = fn (int $discount, int $listed) => $listed ? round($discount * 100 / $listed, 2) : 0.0;
        $listed = (int) $given->sum('listed');
        $total = (int) $given->sum('discount');

        $byCustomer = $given->groupBy('customer')->map(fn (Collection $mine, $name) => [
            $name, $mine->where('counts', true)->count(), (int) $mine->sum('listed'), (int) $mine->sum('discount'), $percent((int) $mine->sum('discount'), (int) $mine->sum('listed')),
        ])->sortByDesc(3)->values()->all();
        $detail = $given->sortBy([['at', 'asc'], ['id', 'asc']])->map(fn ($s) => [
            $this->date($s['day']), $s['number'], $s['customer'], $staff[$s['user_id']] ?? '—', $s['listed'], $s['discount'], $percent($s['discount'], $s['listed']),
        ])->values()->all();

        return [
            'cards' => [
                $this->card('Discounts given', $total),
                $this->card('Sales with a discount', $count, 'int', 'Out of '.$sales->where('counts', true)->count()),
                $this->card('Company price of those sales', $listed),
                $this->card('Average discount', $percent($total, $listed).'%', 'text'),
            ],
            'tables' => [
                $this->table('By customer', ['Customer' => 'text', 'Sales' => 'int', 'Company price' => 'money', 'Discount' => 'money', 'Percent' => 'number'],
                    $byCustomer, $byCustomer ? ['Total', $count, $listed, $total, null] : null, 'No discounts in these dates.'),
                $this->table('Each discount', ['Date' => 'text', 'Sale' => 'text', 'Customer' => 'text', 'Staff' => 'text', 'Company price' => 'money', 'Discount' => 'money', 'Percent' => 'number'],
                    $detail, $detail ? ['Total', null, null, null, $listed, $total, null] : null, 'No discounts.'),
            ],
            'notes' => ['Company price is before VAT is added. Where part of a sale came back, only the kept share is counted.'],
        ];
    }

    // ---- Expenses ------------------------------------------------------------

    private function expensesReport(User $user, array $f): array
    {
        $rows = $this->expenses->query($f['from'], $f['to'], $f['category'])->with(['store', 'user'])
            ->orderBy('expense_date')->orderBy('id')->get();
        $categories = $this->expenses->byCategory($f['from'], $f['to'], $f['category']);
        $total = (int) $categories->sum('total');
        $count = $rows->count();

        $long = Carbon::parse($f['from'])->diffInDays(Carbon::parse($f['to'])) > 62;
        $periods = $rows->groupBy(fn (Expense $e) => $e->expense_date->format($long ? 'Y-m' : 'Y-m-d'))
            ->map(fn (Collection $r, $key) => [$long ? Carbon::parse($key.'-01')->format('F Y') : $this->date($key), $r->count(), (int) $r->sum('amount')])
            ->values()->all();
        $stores = $rows->groupBy(fn (Expense $e) => $e->store?->name ?? 'No store')
            ->map(fn (Collection $r, $name) => [$name, $r->count(), (int) $r->sum('amount')])->values()->all();
        $byCategory = $categories->map(fn ($c) => [$c->category, $c->records, $c->total, $total ? round($c->total * 100 / $total, 1) : 0])->all();
        $detail = $rows->map(fn (Expense $e) => [$this->date($e->expense_date->toDateString()), $e->category, $e->note, $e->reference, $e->user->name, $e->amount])->all();

        $columns = ['Records' => 'int', 'Total' => 'money'];

        return [
            'cards' => [
                $this->card('Total expenses', $total),
                $this->card('Expense records', $count, 'int'),
                $this->card('Average expense', $count ? intdiv($total + intdiv($count, 2), $count) : 0),
                $this->card('Biggest category', $categories->first()->category ?? '—', 'text'),
            ],
            'tables' => [
                $this->table('By category', ['Category' => 'text'] + $columns + ['Share %' => 'number'],
                    $byCategory, $byCategory ? ['Total', $count, $total, null] : null, 'No expenses in these dates.'),
                $this->table('By store', ['Store' => 'text'] + $columns, $stores, $stores ? ['Total', $count, $total] : null, 'No expenses.'),
                $this->table($long ? 'By month' : 'By day', [$long ? 'Month' : 'Date' => 'text'] + $columns, $periods, $periods ? ['Total', $count, $total] : null, 'No expenses.'),
                $this->table('Each expense', ['Date' => 'text', 'Category' => 'text', 'Note' => 'text', 'Receipt' => 'text', 'Recorded by' => 'text', 'Amount' => 'money'],
                    $detail, $detail ? ['Total', null, null, null, null, $total] : null, 'No expenses.'),
            ],
            'notes' => [],
        ];
    }

    // ---- Financial (Profit & Loss) -------------------------------------------

    private function financial(User $user, array $f): array
    {
        $sales = $this->sales($user, $f);
        $sum = $this->sum($sales);
        $categories = $this->expenses->byCategory($f['from'], $f['to']);
        $spent = (int) $categories->sum('total');
        $damaged = $this->damages($f);
        $lost = (int) $damaged->sum('value');
        $net = $sum['profit'] - $spent - $lost;

        $statement = array_merge([
            ['Sales, VAT included, less returns', $sum['net']],
            ['Less VAT', -$sum['tax']],
            ['Revenue', $sum['revenue']],
            ['Less cost of goods sold', -$sum['cost']],
            ['Gross profit', $sum['profit']],
        ], $categories->map(fn ($c) => ["Less expense: {$c->category}", -$c->total])->all(), [
            ['Total expenses', -$spent],
            ['Less damaged stock, at cost', -$lost],
            ['Net profit', $net],
        ]);

        $expenseRows = $this->expenses->query($f['from'], $f['to'])->get()->groupBy(fn (Expense $e) => $e->expense_date->format('Y-m'));
        $salesRows = $sales->groupBy(fn ($s) => substr($s['day'], 0, 7));
        $damagedRows = $damaged->groupBy(fn (DamagedStock $d) => $d->damaged_on->format('Y-m'));
        $months = $salesRows->keys()->merge($expenseRows->keys())->merge($damagedRows->keys())->unique()->sort()->values()->map(function ($month) use ($salesRows, $expenseRows, $damagedRows) {
            $s = $this->sum($salesRows->get($month, collect()));
            $out = (int) $expenseRows->get($month, collect())->sum('amount');

            $broken = (int) $damagedRows->get($month, collect())->sum('value');

            return [Carbon::parse($month.'-01')->format('F Y'), $s['revenue'], $s['cost'], $s['profit'], $out, $broken, $s['profit'] - $out - $broken];
        })->all();

        $bought = Purchase::whereDate('purchase_date', '>=', $f['from'])->whereDate('purchase_date', '<=', $f['to'])->get();
        $memo = [
            ['Stock bought from suppliers, less what was sent back ('.$bought->count().' '.Str::plural('purchase', $bought->count()).')', (int) $bought->sum(fn (Purchase $p) => $p->netTotal())],
        ];

        return [
            'cards' => [
                $this->card('Revenue', $sum['revenue'], note: 'Without VAT'),
                $this->card('Cost of goods', $sum['cost']),
                $this->card('Gross profit', $sum['profit']),
                $this->card('Expenses', $spent),
                $this->card('Damaged stock', $lost, note: 'At cost'),
                $this->card('Net profit', $net, note: $sum['revenue'] ? round($net * 100 / $sum['revenue'], 1).'% of revenue' : null),
            ],
            'tables' => array_values(array_filter([
                $this->table('Profit and loss', ['Line' => 'text', 'Amount' => 'money'], $statement, null, ''),
                count($months) > 1 ? $this->table('By month', ['Month' => 'text', 'Revenue' => 'money', 'Cost of goods' => 'money', 'Gross profit' => 'money', 'Expenses' => 'money', 'Damaged stock' => 'money', 'Net profit' => 'money'],
                    $months, $this->foot($months, 'Total', [1, 2, 3, 4, 5, 6]), '') : null,
                $this->table('Not counted in the profit above', ['For information' => 'text', 'Amount' => 'money'], $memo, null, ''),
            ])),
            'notes' => $this->costNotes($sales),
        ];
    }

    // ---- The shared figures --------------------------------------------------

    /** @return Collection<int, DamagedStock> */
    private function damages(array $f): Collection
    {
        return DamagedStock::approved()->whereDate('damaged_on', '>=', $f['from'])->whereDate('damaged_on', '<=', $f['to'])->get();
    }

    /**
     * One row for each sale made in the dates, and one for each return made in them against a sale
     * from an earlier day. A return row is negative and is not a transaction.
     */
    private function sales(User $user, array $f): Collection
    {
        [$start, $end] = $this->span($f);

        $sales = Sale::query()->visibleTo($user)
            ->where(fn ($q) => $q->whereBetween('sold_at', [$start, $end])
                ->orWhereHas('returns', fn ($r) => $r->whereBetween('returned_at', [$start, $end]))
                ->orWhereHas('refund', fn ($r) => $r->whereBetween('refunded_at', [$start, $end])))
            ->with([...SaleDays::RELATIONS, 'items.product.category', 'payments', 'credit.payments', 'customer'])
            ->get();

        return $sales->flatMap(fn (Sale $sale) => $this->rows($sale))
            ->filter(fn ($r) => $r['day'] >= $f['from'] && $r['day'] <= $f['to'])
            ->when($f['status'], fn (Collection $rows, $status) => $rows->filter(fn ($r) => $r['paidState'] === $status))
            ->when($f['method'], fn (Collection $rows, $method) => $rows->filter(fn ($r) => in_array($method, $r['methods'], true)))
            ->values();
    }

    private function rows(Sale $sale): array
    {
        // What has been paid and is still owed is the sale as it stands now.
        $completed = $sale->status === 'completed';
        $owing = $completed ? (int) $sale->credit?->outstanding() : 0;
        $received = $completed ? $sale->netTotal() - $owing : 0;

        // How the kept sale has been paid: till and later payments, less what went back.
        $paidBy = [];
        $add = function (?string $method, int $amount) use (&$paidBy) {
            if ($amount !== 0) {
                $method ??= 'Not recorded';
                $paidBy[$method] = ($paidBy[$method] ?? 0) + $amount;
            }
        };
        $methods = [];
        foreach ($sale->payments->where('is_deposit', false) as $p) {
            $add($p->method, (int) $p->amount);
            $methods[] = $p->method;
        }
        foreach ($sale->credit?->payments ?? [] as $p) {
            $add($p->method, (int) $p->amount);
            $methods[] = $p->method;
        }
        foreach ($sale->returns->where('status', '!=', 'swapped') as $r) {
            $add($r->refund_method, -(int) $r->money_back);
            $add(Checkout::STORE_CREDIT, -(int) $r->store_credit);
        }
        if ($completed) {
            $add('Not recorded', $received - array_sum($paidBy)); // payments made before they were itemised
        }
        if ($sale->credit) {
            $methods[] = Checkout::CREDIT;
        }

        return array_map(function (array $entry) use ($sale, $completed, $owing, $received, $paidBy, $methods) {
            $lines = array_map(function (array $line) {
                $item = $line['item'];

                return [
                    'key' => $item->product_id ? "p{$item->product_id}" : "s{$item->service_id}:{$item->name}",
                    'name' => $item->product?->name ?? $item->name,
                    'product_id' => $item->product_id,
                    'category' => $item->product_id ? ($item->product?->category?->name ?? 'No category') : 'Services',
                    'unit' => $item->product?->unit ?? 'Service',
                    'units' => $line['quantity'] * ($item->product_id ? (int) $item->units_per_bulk : 1),
                    'gross' => $line['gross'],
                    'cost' => $line['cost'],
                    'uncosted' => $item->product_id && (int) $item->unit_cost === 0 ? ($item->product?->name ?? $item->name) : null,
                ];
            }, $entry['lines']);
            $cost = array_sum(array_column($lines, 'cost'));
            $sold = $entry['sold'];

            return [
                'id' => $sale->id,
                'customer_id' => $sale->customer_id,
                'user_id' => $sale->user_id,
                'number' => $sale->number,
                'at' => $entry['at']->getTimestamp(),
                'day' => $entry['day'],
                'customer' => $sale->customer?->name ?? 'Walk-in Customer',
                'state' => $sold ? ucfirst($sale->status) : 'Returned on a later day',
                'counts' => $entry['counts'],
                'gross' => $entry['gross'],
                'deducted' => $entry['deducted'],
                'net' => $entry['net'],
                'tax' => $entry['tax'],
                'revenue' => $entry['net'] - $entry['tax'],
                'cost' => $cost,
                'profit' => $entry['net'] - $entry['tax'] - $cost,
                'discount' => $entry['discount'],
                'listed' => $entry['listed'],
                'owing' => $sold ? $owing : 0,
                'received' => $sold ? $received : 0,
                'paidState' => match (true) {
                    ! $completed => null,
                    $owing === 0 => 'paid',
                    $received > 0 => 'partial',
                    default => 'unpaid',
                },
                'paidBy' => $sold && $completed ? $paidBy : [],
                'methods' => array_values(array_unique($methods)),
                'lines' => $lines,
            ];
        }, SaleDays::of($sale, $this->zone));
    }

    private function sum(Collection $sales): array
    {
        $out = ['count' => $sales->where('counts', true)->count()];
        foreach (['gross', 'deducted', 'net', 'tax', 'revenue', 'cost', 'profit', 'discount', 'owing', 'received'] as $key) {
            $out[$key] = (int) $sales->sum($key);
        }

        return $out;
    }

    /**
     * Money that changed hands in the dates, one row per movement. The same figures as the dashboard.
     *
     * @return Collection<int, array{day: string, method: string, sales: int, debts: int, back: int}>
     */
    private function money(User $user, array $f): Collection
    {
        [$start, $end] = $this->span($f);
        $own = fn () => Sale::query()->visibleTo($user)->select('id');
        $row = fn ($at, ?string $method, int $sales = 0, int $debts = 0, int $back = 0) => [
            'day' => Carbon::parse($at, 'UTC')->setTimezone($this->zone)->toDateString(),
            'method' => $method ?? 'Not recorded', 'sales' => $sales, 'debts' => $debts, 'back' => $back,
        ];

        // A till payment belongs to the day of its sale, so back-dated sales land correctly.
        $dates = Sale::query()->visibleTo($user)->whereBetween('sold_at', [$start, $end])->pluck('sold_at', 'id');
        $till = Payment::whereIn('sale_id', $dates->keys())->where('method', '!=', Checkout::STORE_CREDIT)->get()
            ->map(fn ($p) => $row($dates[$p->sale_id], $p->method, sales: (int) $p->amount));
        $debts = CreditPayment::whereBetween('paid_at', [$start, $end])
            ->when(! $user->hasPermission('dashboard.view_all_team'), fn ($q) => $q->where('user_id', $user->id))->get()
            ->map(fn ($p) => $row($p->paid_at, $p->method, debts: (int) $p->amount));
        $refunds = Refund::whereIn('sale_id', $own())->whereBetween('refunded_at', [$start, $end])->where('amount', '>', 0)->get()
            ->map(fn ($r) => $row($r->refunded_at, $r->method, back: (int) $r->amount));
        $returns = SaleReturn::whereIn('sale_id', $own())->whereBetween('returned_at', [$start, $end])->where('money_back', '>', 0)->get()
            ->map(fn ($r) => $row($r->returned_at, $r->refund_method, back: (int) $r->money_back));

        return collect()->concat($till)->concat($debts)->concat($refunds)->concat($returns);
    }

    /** Revenue by product, with each sale's discount shared over its lines so the list adds up to revenue. */
    private function products(Collection $sales): array
    {
        $products = [];
        foreach ($sales as $sale) {
            $gross = array_sum(array_column($sale['lines'], 'gross'));
            $left = $sale['revenue'];
            foreach ($sale['lines'] as $i => $line) {
                $share = $i === array_key_last($sale['lines']) ? $left
                    : ($gross !== 0 ? (int) round($sale['revenue'] * $line['gross'] / $gross) : 0);
                $left -= $share;
                $products[$line['key']] ??= ['name' => $line['name'], 'unit' => $line['unit'], 'product_id' => $line['product_id'],
                    'category' => $line['category'], 'units' => 0.0, 'revenue' => 0, 'cost' => 0];
                $products[$line['key']]['cost'] += $line['cost'];
                $products[$line['key']]['units'] += $line['units'];
                $products[$line['key']]['revenue'] += $share;
            }
        }

        return collect($products)->reject(fn ($p) => $p['units'] == 0 && $p['revenue'] === 0 && $p['cost'] === 0)
            ->sortBy([['revenue', 'desc'], ['name', 'asc']])->values()->all();
    }

    private function costNotes(Collection $sales): array
    {
        $uncosted = $sales->flatMap(fn ($s) => array_column($s['lines'], 'uncosted'))->filter()->unique()->values();

        return $uncosted->isEmpty() ? [] : ['Sold with no cost price, so profit is overstated: '.$uncosted->take(10)->implode(', ').($uncosted->count() > 10 ? '…' : '').'.'];
    }

    /** @return array{0: Carbon, 1: Carbon} the dates as moments in UTC */
    private function span(array $f): array
    {
        return [Carbon::parse($f['from'], $this->zone)->startOfDay()->utc(), Carbon::parse($f['to'], $this->zone)->endOfDay()->utc()];
    }

    /** 1,200 or 2.5, without trailing noughts. */
    private function plain(float $number): string
    {
        return rtrim(rtrim(number_format($number, 3), '0'), '.');
    }

    private function date(string $day): string
    {
        return fmt_date($day.' 12:00');
    }

    private function card(string $label, int|string $value, string $type = 'money', ?string $note = null): array
    {
        return compact('label', 'value', 'type', 'note');
    }

    private function table(string $title, array $columns, array $rows, ?array $foot, string $empty, bool $excelOnly = false): array
    {
        return compact('title', 'columns', 'rows', 'foot', 'empty', 'excelOnly');
    }

    /** A totals row: the label, then the sum of each listed column. */
    private function foot(array $rows, string $label, array $columns): array
    {
        $foot = array_fill(0, count($rows[0]), null);
        $foot[0] = $label;
        foreach ($columns as $i) {
            $foot[$i] = array_sum(array_column($rows, $i));
        }

        return $foot;
    }
}
