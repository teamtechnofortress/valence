<?php

namespace App\Services\Concerns;

use App\Models\Credit;
use App\Models\CreditPayment;
use App\Models\Customer;
use App\Models\Refund;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\User;
use App\Services\Checkout;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The client's daily sheet as a report: for each salesman the old debt, what they bought, what came
 * off, how they paid (method by method) and what they owe at the end, plus every product and quantity.
 * Everyone who buys is a salesman; sales with nobody chosen show as Walk-in.
 *
 * Old debt + Sales + Other debts - Discounts - Returns - Money paid = New debt.
 */
trait SalesmenReport
{
    /** How many salesmen sit side by side before the table carries on underneath. */
    private const PER_TABLE = 6;

    private function salesmenReport(User $user, array $f): array
    {
        $only = $f['salesman'] ? (int) $f['salesman'] : null;
        $mine = fn (Collection $rows) => $only === null ? $rows : $rows->where('who', $only)->values();

        [$events, $payments, $bought] = $this->salesmanEvents($f);
        $events = $mine($events);
        $payments = $mine($payments)->sortBy([['at', 'asc']])->values();
        $bought = $mine($bought)->sortBy([['at', 'asc']])->values();
        $old = $this->debtBefore($f['from']);
        $old = $only === null ? $old : $old->only($only);
        $lines = $mine($this->sales($user, ['status' => null, 'method' => null] + $f)
            ->flatMap(fn ($s) => array_map(fn ($l) => $l + ['who' => (int) $s['customer_id'], 'day' => $s['day']], $s['lines'])));

        // Anyone who bought, paid or still owes.
        $ids = $events->pluck('who')->merge($old->filter()->keys())->merge($lines->pluck('who'))
            ->when($only !== null, fn ($c) => $c->push($only))->unique()->values();
        $names = Customer::withTrashed()->whereIn('id', $ids)->pluck('name', 'id');
        $name = fn (int $id) => $id ? ($names[$id] ?? '—') : 'Walk-in Customer';

        $sum = fn (Collection $rows, string $kind) => (int) $rows->where('kind', $kind)->sum('amount');
        $account = function (Collection $rows, int $before) use ($sum) {
            $figures = ['old' => $before, 'sales' => $sum($rows, 'sales'), 'debts' => $sum($rows, 'debts'),
                'discount' => $sum($rows, 'discount'), 'returns' => $sum($rows, 'returns'),
                'paid' => $rows->where('kind', 'paid')->groupBy('method')->map(fn ($m) => (int) $m->sum('amount'))->all()];
            $figures['new'] = $before + $figures['sales'] + $figures['debts'] - $figures['discount'] - $figures['returns'] - array_sum($figures['paid']);

            return $figures;
        };

        $people = $ids->mapWithKeys(fn ($id) => [$id => $account($events->where('who', $id), (int) $old->get($id, 0))])
            ->sortBy(fn ($a, $id) => sprintf('%d|%020d|%s', $id ? 0 : 1, PHP_INT_MAX - $a['sales'], mb_strtolower($name($id))));
        $all = $account($events, (int) $old->sum());

        $methods = collect($all['paid'])->keys()->sortBy(fn ($m) => ($m === 'Cash' ? '0' : '1').$m)->values();
        $accountRows = collect([['Old debt', fn ($a) => $a['old']], ['Sales', fn ($a) => $a['sales']]])
            ->when($all['debts'] !== 0, fn ($c) => $c->push(['Other debts written down', fn ($a) => $a['debts']]))
            ->push(['Less discounts', fn ($a) => $a['discount']], ['Less returns', fn ($a) => $a['returns']])
            ->concat($methods->map(fn ($m) => ["Paid: {$m}", fn ($a) => $a['paid'][$m] ?? 0]))
            ->push(['New debt', fn ($a) => $a['new']]);

        $cash = $all['paid']['Cash'] ?? 0;
        $other = array_sum($all['paid']) - $cash - ($all['paid'][Checkout::STORE_CREDIT] ?? 0);

        return [
            'cards' => [
                $this->card('Sales', $all['sales'] - $all['discount'] - $all['returns'], note: 'After discounts and returns'),
                $this->card('Quantity bought', $this->plain((float) $lines->sum('units')), 'text'),
                $this->card('Paid in cash', $cash),
                $this->card('Paid by transfer and other', $other, note: 'Each method is listed below'),
                $this->card('Old debt', $all['old'], note: 'Owed before these dates'),
                $this->card('New debt', $all['new'], note: 'Owed at the end of these dates'),
            ],
            'tables' => [
                ...$this->sideBySide('Salesman accounts', 'Account', $people->keys(), $name, 'money',
                    $accountRows->map(fn ($r) => [$r[0], fn ($id) => $r[1]($people[$id]), $r[1]($all)])->all(), 'No salesman has anything in these dates.'),
                ...$this->productsBought($lines, $people->keys(), $name, $only),
                $this->periodTable($f, $events, $lines, $all['old']),
                $this->table('Payments', ['Date' => 'text', 'Salesman' => 'text', 'Method' => 'text', 'For' => 'text', 'Amount' => 'money'],
                    $rows = $payments->map(fn ($p) => [$this->date($p['day']), $name($p['who']), $p['method'], $p['for'], $p['amount']])->all(),
                    $rows ? $this->foot($rows, 'Total', [4]) : null, 'No money was paid in these dates.'),
                // Line by line on screen for one salesman; for everyone it is long, so it goes to Excel.
                $this->table('Sales one by one', ['Date' => 'text', 'Sale' => 'text', 'Salesman' => 'text', 'Products' => 'text', 'Amount' => 'money'],
                    $rows = $bought->map(fn ($s) => [$this->date($s['day']), $s['number'], $name($s['who']), $s['items'], $s['amount']])->all(),
                    $rows ? $this->foot($rows, 'Total', [4]) : null, 'Nothing was bought in these dates.', $only === null),
            ],
            'notes' => ['Sales are at the company price; discounts and returns are taken off on their own lines. Product quantities and values are what was kept after returns.'],
        ];
    }

    /**
     * What moved on each salesman's account in the dates.
     *
     * @return array{0: Collection, 1: Collection, 2: Collection} account events, payments, sales
     */
    private function salesmanEvents(array $f): array
    {
        [$start, $end] = $this->span($f);
        $day = fn ($at) => Carbon::parse($at, 'UTC')->setTimezone($this->zone)->toDateString();
        $events = $payments = $bought = [];
        $event = function (?int $who, $at, string $kind, int $amount, ?string $method = null) use (&$events, $day) {
            if ($amount !== 0) {
                $events[] = ['who' => (int) $who, 'day' => $day($at), 'kind' => $kind, 'amount' => $amount, 'method' => $method];
            }
        };
        // Money in (or, when negative, handed back).
        $paid = function (?int $who, $at, ?string $method, int $amount, string $for) use (&$payments, $event, $day) {
            if ($amount !== 0) {
                $method ??= 'Not recorded';
                $event($who, $at, 'paid', $amount, $method);
                $payments[] = ['who' => (int) $who, 'at' => Carbon::parse($at, 'UTC')->getTimestamp(), 'day' => $day($at), 'method' => $method, 'for' => $for, 'amount' => $amount];
            }
        };

        foreach (Sale::whereBetween('sold_at', [$start, $end])->with(['items', 'payments', 'credit'])->get() as $sale) {
            $who = $sale->customer_id;
            $event($who, $sale->sold_at, 'sales', $sale->total + $sale->discount);
            $event($who, $sale->sold_at, 'discount', $sale->discount);
            foreach ($sale->payments as $p) {
                $paid($who, $sale->sold_at, $p->method, (int) $p->amount, $sale->number);
            }
            // Paid before payments were listed one by one (imported sales).
            $paid($who, $sale->sold_at, null, $sale->total - (int) $sale->payments->sum('amount') - (int) $sale->credit?->amount_owed, $sale->number);
            $bought[] = ['who' => (int) $who, 'at' => $sale->sold_at->getTimestamp(), 'day' => $day($sale->sold_at), 'number' => $sale->number, 'amount' => (int) $sale->total,
                'items' => $sale->items->map(fn ($i) => $this->plain((float) $i->quantity).' × '.$i->name)->implode(', ')];
        }

        foreach (CreditPayment::whereBetween('paid_at', [$start, $end])->with('credit.sale')->get() as $p) {
            $paid($p->credit->customer_id, $p->paid_at, $p->method, (int) $p->amount, $p->credit->reference());
        }

        foreach (SaleReturn::whereBetween('returned_at', [$start, $end])->where('status', '!=', 'swapped')->with('sale')->get() as $r) {
            $who = $r->sale->customer_id;
            $event($who, $r->returned_at, 'returns', (int) $r->value);
            $paid($who, $r->returned_at, $r->refund_method, -(int) $r->money_back, $r->number);
            $paid($who, $r->returned_at, Checkout::STORE_CREDIT, -(int) $r->store_credit, $r->number);
        }

        foreach (Refund::whereBetween('refunded_at', [$start, $end])->with('sale.payments')->get() as $r) {
            $who = $r->sale->customer_id;
            $event($who, $r->refunded_at, 'returns', $r->sale->netTotal());
            $paid($who, $r->refunded_at, $r->method, -(int) $r->amount, $r->sale->number);
            $paid($who, $r->refunded_at, Checkout::STORE_CREDIT, -(int) $r->sale->payments->where('method', Checkout::STORE_CREDIT)->sum('amount'), $r->sale->number);
        }

        // Debts written down that were never a sale. What was paid before that moved no money.
        foreach (Credit::whereNull('sale_id')->whereDate('started_on', '>=', $f['from'])->whereDate('started_on', '<=', $f['to'])->with('payments')->get() as $c) {
            $events[] = ['who' => (int) $c->customer_id, 'day' => $c->started_on->toDateString(), 'kind' => 'debts',
                'amount' => $c->amount_owed - ($c->amount_paid - (int) $c->payments->sum('amount')), 'method' => null];
        }

        return [collect($events), collect($payments), collect($bought)];
    }

    /** What each salesman owed when the first of these days began, from the one debt ledger. */
    private function debtBefore(string $from): Collection
    {
        $before = fn ($at) => Carbon::parse($at, 'UTC')->setTimezone($this->zone)->toDateString() < $from;

        return Credit::with(['payments', 'sale.returns', 'sale.refund'])->get()->groupBy(fn (Credit $c) => (int) $c->customer_id)
            ->map(fn (Collection $credits) => (int) $credits->sum(function (Credit $c) use ($from, $before) {
                $sale = $c->sale;
                if ($sale ? ! $before($sale->sold_at) : $c->started_on->toDateString() >= $from) {
                    return 0;
                }
                $owed = $c->amount_owed - ($sale ? 0 : $c->amount_paid - (int) $c->payments->sum('amount'));
                $owed -= (int) $c->payments->filter(fn ($p) => $before($p->paid_at))->sum('amount');
                $owed -= (int) $sale?->returns->filter(fn ($r) => $before($r->returned_at))->sum('debt_reduced');
                if ($c->status === 'cancelled' && $sale?->refund && $before($sale->refund->refunded_at)) {
                    $owed -= $c->amount_owed - $c->amount_paid - $c->amount_returned;
                }

                return $owed;
            }));
    }

    /**
     * Salesmen across the top and a total at the end, as on the paper sheet.
     *
     * @param  list<array{0: string, 1: \Closure, 2: int|float}>  $lines  label, value for a salesman id, total
     */
    private function sideBySide(string $title, string $first, Collection $ids, \Closure $name, string $type, array $lines, string $empty, array $extra = []): array
    {
        if ($ids->isEmpty()) {
            return [$this->table($title, [$first => 'text'], [], null, $empty)];
        }
        $groups = $ids->chunk(self::PER_TABLE)->values();

        return $groups->map(function (Collection $group, int $n) use ($title, $first, $name, $type, $lines, $empty, $extra, $groups) {
            $last = $n === $groups->count() - 1;
            $columns = [$first => 'text'];
            foreach ($group as $id) {
                $label = $name($id);
                while (isset($columns[$label]) || $label === 'Total') {
                    $label .= ' ';
                }
                $columns[$label] = $type;
            }
            if ($last) {
                $columns += ['Total' => $type] + array_map(fn ($e) => $e[0], $extra);
            }
            $rows = array_map(fn ($line) => [
                $line[0], ...$group->map(fn ($id) => $line[1]($id))->values()->all(),
                ...($last ? [$line[2], ...array_values(array_map(fn ($e) => $e[1]($line[0]), $extra))] : []),
            ], $lines);

            return $this->table($title.($n ? ' ('.($n + 1).')' : ''), $columns, $rows, null, $empty);
        })->all();
    }

    private function productsBought(Collection $lines, Collection $ids, \Closure $name, ?int $only): array
    {
        $products = $lines->groupBy('key')->map(fn (Collection $mine) => [
            'name' => $mine->first()['name'], 'unit' => $mine->first()['unit'], 'units' => (float) $mine->sum('units'),
            'value' => (int) $mine->sum('gross'), 'by' => $mine->groupBy('who')->map(fn ($m) => (float) $m->sum('units')),
        ])->reject(fn ($p) => $p['units'] == 0 && $p['value'] === 0)->sortBy([['name', 'asc']])->values();

        if ($only !== null || $products->isEmpty()) {
            $rows = $products->map(fn ($p) => [$p['name'], $p['units'], $p['unit'], $p['value']])->all();

            return [$this->table('Products bought', ['Product' => 'text', 'Quantity' => 'number', 'Unit' => 'text', 'Value' => 'money'],
                $rows, $rows ? $this->foot($rows, 'Total', [1, 3]) : null, 'Nothing was bought in these dates.')];
        }

        // Only the salesmen who bought something get a column.
        $buyers = $ids->filter(fn ($id) => $lines->contains('who', $id))->values();
        $labels = $products->map(fn ($p) => $p['name'].' ('.$p['unit'].')');
        $values = $labels->combine($products->pluck('value'));
        $rows = $products->map(fn ($p, $i) => [$labels[$i], fn ($id) => $p['by']->get($id) ?: null, $p['units']])->all();
        $rows[] = ['Total quantity', fn ($id) => (float) $lines->where('who', $id)->sum('units'), (float) $products->sum('units')];
        $values['Total quantity'] = (int) $products->sum('value');

        return $this->sideBySide('Products bought', 'Product', $buyers, $name, 'number', $rows, 'Nothing was bought in these dates.',
            ['Value' => ['money', fn (string $label) => $values[$label]]]);
    }

    /** Day by day, or month by month for long ranges such as a year. */
    private function periodTable(array $f, Collection $events, Collection $lines, int $debt): array
    {
        $monthly = Carbon::parse($f['from'])->diffInDays(Carbon::parse($f['to'])) > 62;
        $key = fn ($row) => substr($row['day'], 0, $monthly ? 7 : 10);
        $byTime = $events->groupBy($key);
        $units = $lines->groupBy($key);

        $rows = [];
        foreach ($byTime->keys()->merge($units->keys())->unique()->sort() as $time) {
            $e = $byTime->get($time, collect());
            $sum = fn (string $kind) => (int) $e->where('kind', $kind)->sum('amount');
            $cash = (int) $e->where('kind', 'paid')->where('method', 'Cash')->sum('amount');
            $debt += $sum('sales') + $sum('debts') - $sum('discount') - $sum('returns') - $sum('paid');
            $rows[] = [$monthly ? Carbon::parse($time.'-01')->format('F Y') : $this->date($time), (float) $units->get($time, collect())->sum('units'),
                $sum('sales') - $sum('discount'), $sum('returns'), $cash, $sum('paid') - $cash, $debt];
        }

        return $this->table($monthly ? 'Month by month' : 'Day by day',
            [$monthly ? 'Month' : 'Date' => 'text', 'Quantity' => 'number', 'Sales' => 'money', 'Returns' => 'money', 'Cash' => 'money', 'Transfer and other' => 'money', 'Debt at the end' => 'money'],
            $rows, $rows ? array_replace($this->foot($rows, 'Total', [1, 2, 3, 4, 5]), [6 => null]) : null, 'Nothing happened in these dates.');
    }
}
