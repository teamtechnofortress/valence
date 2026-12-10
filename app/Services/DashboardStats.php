<?php

namespace App\Services;

use App\Models\Credit;
use App\Models\CreditPayment;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Refund;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The figures on the dashboard (spec Section 6, plus the client's three: money received,
 * debt and returned value). Days and months are the business's own, not UTC.
 * Without "view all team transactions" every sales figure covers the user's own sales only.
 */
class DashboardStats
{
    public function __construct(private Settings $settings, private Expenses $expenses, private DaySummary $day) {}

    public function for(User $user): array
    {
        $zone = $this->settings->get($user->business_id, 'timezone');
        $now = Carbon::now($zone);
        $month = $now->copy()->startOfMonth();
        $lastMonth = $month->copy()->subMonthNoOverflow();

        // Month so far is compared with the same stretch of last month, not the whole of it.
        $periods = [
            'today' => [$now->copy()->startOfDay(), $now->copy()->endOfDay()],
            'yesterday' => [$now->copy()->subDay()->startOfDay(), $now->copy()->subDay()->endOfDay()],
            'month' => [$month, $now->copy()->endOfDay()],
            'last' => [$lastMonth, $now->copy()->subMonthNoOverflow()->endOfDay()],
        ];

        $can = [
            'money' => $user->hasPermission('sales.view'),
            'debt' => $user->hasPermission('credits.view'),
            'profit' => $user->hasPermission('dashboard.view_all_team') && $user->hasPermission('reports.view'),
            'stock' => $user->hasPermission('products.view'),
            'customers' => $user->hasPermission('customers.view'),
            'spent' => $user->hasPermission('expenses.view'),
        ];

        $money = $can['money'] ? $this->money($user, $periods) : null;

        return [
            'day' => $this->day->for($user, $periods['today'], $money),
            'can' => $can,
            'ownOnly' => ! $user->hasPermission('dashboard.view_all_team'),
            'money' => $money,
            'sales' => $can['money'] ? $this->sales($user, $periods, $zone, $can['profit']) : null,
            'debt' => $can['debt'] ? $this->debt($user, $now) + ['before' => $this->debtAsAt($user, $now->copy()->subMonthNoOverflow()->endOfDay())] : null,
            'stock' => $can['stock'] ? $this->stock($user) : null,
            'spent' => $can['spent'] ? $this->spent($periods) : null,
            'customers' => $can['customers'] ? [
                'total' => Customer::count(),
                'month' => Customer::where('created_at', '>=', $month->copy()->utc())->count(),
            ] : null,
        ];
    }

    private function visible(User $user): Builder
    {
        return Sale::query()->visibleTo($user);
    }

    private function within($moment, array $period): bool
    {
        return Carbon::parse($moment, 'UTC')->betweenIncluded(...$period);
    }

    /**
     * Cash basis: what came in at the till (never store credit, which is not new money) and
     * as later debt payments, less what was handed back through refunds and returns.
     */
    private function money(User $user, array $periods): array
    {
        $ids = fn () => $this->visible($user)->select('id');
        $paid = fn () => Payment::whereIn('sale_id', $ids())->where('method', '!=', Checkout::STORE_CREDIT);

        $since = $periods['last'][0]->copy()->utc();
        // A payment belongs to the day of its sale, so back-dated and imported sales land correctly.
        $dates = $this->visible($user)->where('sold_at', '>=', $since)->pluck('sold_at', 'id');
        $in = $paid()->whereIn('sale_id', $this->visible($user)->where('sold_at', '>=', $since)->select('id'))
            ->get(['sale_id', 'method', 'amount'])
            ->map(fn ($p) => ['at' => $dates[$p->sale_id], 'method' => $p->method, 'amount' => (int) $p->amount]);

        // Later payments on debts: all of them, or only those this user took.
        $repaid = fn () => CreditPayment::query()->when(! $user->hasPermission('dashboard.view_all_team'), fn ($q) => $q->where('user_id', $user->id));
        $in = $in->concat($repaid()->where('paid_at', '>=', $since)->get()
            ->map(fn ($p) => ['at' => $p->paid_at, 'method' => $p->method, 'amount' => (int) $p->amount]));

        $refunds = Refund::whereIn('sale_id', $ids())->where('refunded_at', '>=', $since)->with('sale')->get();
        $returns = SaleReturn::whereIn('sale_id', $ids())->where('returned_at', '>=', $since)->where('status', '!=', 'swapped')->get();

        $out = $refunds->map(fn ($r) => ['at' => $r->refunded_at, 'amount' => (int) $r->amount])
            ->concat($returns->map(fn ($r) => ['at' => $r->returned_at, 'amount' => (int) $r->money_back]));

        // Goods that came back: partial returns plus whole sales that were refunded.
        $goods = $returns->map(fn ($r) => ['at' => $r->returned_at, 'amount' => (int) $r->value])
            ->concat($refunds->map(fn ($r) => ['at' => $r->refunded_at, 'amount' => $r->sale->netTotal()]));

        $sum = fn (Collection $rows, string $p) => (int) $rows->filter(fn ($r) => $this->within($r['at'], $periods[$p]))->sum('amount');
        $count = fn (Collection $rows) => $rows->filter(fn ($r) => $this->within($r['at'], $periods['month']))->count();

        $figures = [];
        foreach (array_keys($periods) as $p) {
            $figures[$p] = [
                'in' => $sum($in, $p),
                'out' => $sum($out, $p),
                'received' => $sum($in, $p) - $sum($out, $p),
                'returned' => $sum($goods, $p),
            ];
        }

        return $figures + [
            'allTime' => (int) $paid()->sum('amount')
                + (int) $repaid()->sum('amount')
                - (int) Refund::whereIn('sale_id', $ids())->sum('amount')
                - (int) SaleReturn::whereIn('sale_id', $ids())->sum('money_back'),
            'todayMethods' => $this->shares($in->filter(fn ($r) => $this->within($r['at'], $periods['today']))
                ->groupBy('method')->map(fn ($rows) => (int) $rows->sum('amount'))),
            'returnCount' => $count($returns->map(fn ($r) => ['at' => $r->returned_at])),
            'refundCount' => $count($refunds->map(fn ($r) => ['at' => $r->refunded_at])),
            'methods' => $this->shares($in->filter(fn ($r) => $this->within($r['at'], $periods['month']))
                ->groupBy('method')->map(fn ($rows) => (int) $rows->sum('amount'))),
        ];
    }

    /** Expenses by the date written on them, for the whole business, as on the Expenses page. */
    private function spent(array $periods): array
    {
        $total = fn (?array $period) => (int) $this->expenses
            ->query($period ? $period[0]->toDateString() : null, $period ? $period[1]->toDateString() : null)->sum('amount');

        return array_map($total, $periods) + ['allTime' => $total(null)];
    }

    private function sales(User $user, array $periods, string $zone, bool $withProfit): array
    {
        $since = $periods['last'][0]->copy()->utc();
        $kept = fn () => $this->visible($user)->where('status', 'completed')->where('sold_at', '>=', $since);

        // The same rule as the reports: a later return comes off the day it was made.
        $sales = $this->visible($user)
            ->where(fn ($q) => $q->where('sold_at', '>=', $since)
                ->orWhereHas('returns', fn ($r) => $r->where('returned_at', '>=', $since))
                ->orWhereHas('refund', fn ($r) => $r->where('refunded_at', '>=', $since)))
            ->with(SaleDays::RELATIONS)->get();
        $onCredit = (int) Credit::owing()->whereIn('sale_id', $kept()->where('sold_at', '>=', $periods['month'][0]->copy()->utc())->select('id'))
            ->sum(DB::raw(Credit::OUTSTANDING_SQL));
        $products = Product::withTrashed()->with('category')
            ->whereIn('id', $sales->flatMap->items->pluck('product_id')->filter()->unique())->get()->keyBy('id');

        $figures = [];
        foreach ($periods as $name => $period) {
            $figures[$name] = ['revenue' => 0, 'count' => 0, 'cases' => 0.0, 'profit' => 0, 'discount' => 0];
        }

        $trend = [];
        for ($i = 29; $i >= 0; $i--) {
            $trend[$periods['today'][0]->copy()->subDays($i)->toDateString()] = 0;
        }

        $top = $categories = $uncosted = [];

        foreach ($sales->flatMap(fn (Sale $sale) => SaleDays::of($sale, $zone)) as $entry) {
            if (isset($trend[$entry['day']])) {
                $trend[$entry['day']] += $entry['net'];
            }

            $cases = 0.0;
            $cost = 0;
            $lines = [];
            foreach ($entry['lines'] as $line) {
                $item = $line['item'];
                $product = $products->get($item->product_id);
                $isCase = $item->bulk_unit !== null || ($product && in_array($product->unit, WholesaleDiscount::CASE_UNITS, true));
                $cases += $isCase ? $line['quantity'] : 0;
                $cost += $line['cost'];
                $lines[] = [$item, $product, $isCase ? $line['quantity'] : 0.0, $line['gross']];
            }

            // Tax is not profit; a part-returned sale keeps only its share of what was charged. As in the reports.
            $profit = $entry['net'] - $entry['tax'] - $cost;

            foreach ($periods as $name => $period) {
                if (! $this->within($entry['at'], $period)) {
                    continue;
                }
                $figures[$name]['revenue'] += $entry['net'];
                $figures[$name]['count'] += $entry['counts'] ? 1 : 0;
                $figures[$name]['cases'] += $cases;
                $figures[$name]['profit'] += $withProfit ? $profit : 0;
                $figures[$name]['discount'] += $entry['discount'];
            }

            if (! $this->within($entry['at'], $periods['month'])) {
                continue;
            }
            foreach ($lines as [$item, $product, $lineCases, $value]) {
                $category = $item->product_id ? ($product?->category?->name ?? 'No category') : 'Services';
                $categories[$category] = ($categories[$category] ?? 0) + $value;
                if (! $product) {
                    continue;
                }
                $top[$product->id] ??= ['name' => $product->name, 'image' => $product->image_url, 'cases' => 0.0, 'value' => 0];
                $top[$product->id]['cases'] += $lineCases;
                $top[$product->id]['value'] += $value;
                if ((int) $item->unit_cost === 0) {
                    $uncosted[$product->id] = $product->name;
                }
            }
        }
        $categories = array_filter($categories, fn ($value) => $value > 0);

        $all = max(1, array_sum($categories));

        return $figures + [
            'onCredit' => $onCredit,
            'transactions' => $this->visible($user)->where('status', 'completed')->count(),
            'owing' => Credit::whereIn('sale_id', $this->visible($user)->select('id'))->where('status', '!=', 'cancelled')
                ->whereRaw('amount_owed - amount_paid - amount_returned > 0')->count(),
            'trend' => $trend,
            'top' => collect($top)->where('value', '>', 0)->sortByDesc('value')->take(5)
                ->map(fn ($p) => $p + ['share' => $p['value'] * 100 / $all])->values(),
            'categories' => $this->shares(collect($categories)),
            'uncosted' => array_values($uncosted),
        ];
    }

    /** Largest first, anything past the sixth folded into "Other", each with its percentage. */
    private function shares(Collection $amounts): Collection
    {
        $amounts = $amounts->filter()->sortDesc();
        if ($amounts->count() > 6) {
            $other = $amounts->slice(5)->sum();
            $amounts = $amounts->take(5)->put('Other', $other);
        }
        $total = max(1, $amounts->sum());

        return $amounts->map(fn ($amount, $label) => ['label' => $label, 'amount' => $amount, 'share' => $amount * 100 / $total])->values();
    }

    /** What is owed right now, per debtor, longest overdue first. */
    private function debt(User $user, Carbon $now): array
    {
        $credits = Credit::with('customer')->where('status', '!=', 'cancelled')
            ->whereRaw('amount_owed - amount_paid - amount_returned > 0')
            ->when(! $user->hasPermission('dashboard.view_all_team'), fn ($q) => $q->whereIn('sale_id', $this->visible($user)->select('id')))
            ->get();

        $today = Carbon::parse($now->toDateString());
        $debtors = $credits->groupBy('customer_id')->map(function (Collection $rows) use ($today) {
            $late = $rows->filter(fn (Credit $c) => $c->due_date->toDateString() < $today->toDateString());

            return [
                'name' => $rows->first()->customer?->name ?? 'Unknown',
                'salesman' => (bool) $rows->first()->customer?->isSalesman(),
                'amount' => $rows->sum(fn (Credit $c) => $c->outstanding()),
                'overdue' => $late->sum(fn (Credit $c) => $c->outstanding()),
                'days' => $late->isEmpty() ? 0 : (int) Carbon::parse($late->min('due_date')->toDateString())->diffInDays($today),
            ];
        })->sortBy([['days', 'desc'], ['amount', 'desc']])->values();

        return [
            'total' => (int) $debtors->sum('amount'),
            'overdue' => (int) $debtors->sum('overdue'),
            'count' => $debtors->count(),
            'list' => $debtors->take(6),
        ];
    }

    /**
     * What was owed at an earlier moment, worked back from the dated payments, returns and refunds.
     * ponytail: reads every debt each time; keep a monthly snapshot if this ever gets slow.
     */
    private function debtAsAt(User $user, Carbon $moment): int
    {
        $cutoff = $moment->copy()->utc();

        return (int) Credit::with(['payments', 'sale.returns', 'sale.refund'])
            ->whereDate('started_on', '<=', $moment->toDateString())
            ->when(! $user->hasPermission('dashboard.view_all_team'), fn ($q) => $q->whereIn('sale_id', $this->visible($user)->select('id')))
            ->get()
            ->sum(function (Credit $c) use ($cutoff) {
                if ($c->sale?->refund?->refunded_at <= $cutoff && $c->sale?->refund) {
                    return 0;
                }
                $paidAtStart = $c->amount_paid - $c->payments->sum('amount');
                $paid = $c->payments->where('paid_at', '<=', $cutoff)->sum('amount');
                $returned = $c->sale?->returns->where('returned_at', '<=', $cutoff)->sum('debt_reduced') ?? 0;

                return max(0, $c->amount_owed - $paidAtStart - $paid - $returned);
            });
    }

    private function stock(User $user): array
    {
        $fallback = (int) $this->settings->get($user->business_id, 'low_stock_threshold');

        $rows = Product::with('bulkPrices')->where('status', 'active')->get()->map(function (Product $product) use ($fallback) {
            $stock = (float) $product->stock;
            $level = (float) $product->min_stock_level > 0 ? (float) $product->min_stock_level : (float) $fallback;
            $tier = $product->bulkPrices->sortByDesc('units_per_bulk')->first();

            return [
                'id' => $product->id,
                'name' => $product->name,
                'stock' => self::inCases($stock, $product->unit, $tier?->bulk_unit, (int) $tier?->units_per_bulk),
                'level' => self::inCases($level, $product->unit, $tier?->bulk_unit, (int) $tier?->units_per_bulk),
                'low' => $stock <= $level,
                'state' => match (true) {
                    $stock <= 0 => ['bad', 'Out of stock'],
                    $stock <= $level / 2 => ['bad', 'Critical'],
                    $stock <= $level => ['plan', 'Low stock'],
                    default => ['ok', 'In stock'],
                },
                'ratio' => $stock / max(1, $level),
                'quantity' => $stock,
            ];
        })->sortBy([['ratio', 'asc'], ['name', 'asc']])->values();

        return [
            'products' => Product::count(),
            'low' => $rows->where('low', true)->count(),
            'first' => $rows->firstWhere('low', true),
            // The table shows the biggest stock first; the alert above still names the emptiest.
            'list' => $rows->sortBy([['quantity', 'desc'], ['name', 'asc']])->take(8)->values(),
        ];
    }

    /** 58 bottles in crates of 24 reads "2 Crate + 10 Bottle". */
    public static function inCases(float $quantity, string $unit, ?string $bulk, int $per): string
    {
        $number = fn (float $n) => rtrim(rtrim(number_format($n, 3, '.', ','), '0'), '.');

        if (! $bulk || $per < 2 || $quantity < $per) {
            return $number($quantity).' '.$unit;
        }
        $whole = floor($quantity / $per);
        $rest = $quantity - $whole * $per;

        return $number($whole).' '.$bulk.($rest > 0 ? ' + '.$number($rest).' '.$unit : '');
    }
}
