<?php

namespace App\Services\Concerns;

use App\Models\Credit;
use App\Models\CreditPayment;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Collection;

/** Customer, Products and Staff Performance reports. They add up the same sale rows as the Sales Report. */
trait PeopleReports
{
    private function customersReport(User $user, array $f): array
    {
        $sales = $this->sales($user, $f);
        $sum = $this->sum($sales);
        $bought = $sales->groupBy(fn ($s) => $s['customer_id'] ?? 0);

        // What is owed is today's balance from the one debt ledger, whatever the dates.
        $debts = Credit::owing()
            ->when(! $user->hasPermission('dashboard.view_all_team'), fn ($q) => $q->whereIn('sale_id', Sale::query()->visibleTo($user)->select('id')))
            ->get()->groupBy('customer_id');
        $customers = Customer::withTrashed()
            ->whereIn('id', $bought->keys()->filter()->merge($debts->keys())->unique())->get()->keyBy('id');

        $rows = $customers->map(function (Customer $c) use ($bought, $debts) {
            $s = $this->sum($bought->get($c->id, collect()));
            $owed = $debts->get($c->id, collect());
            $onSales = (int) $owed->whereNotNull('sale_id')->sum(fn (Credit $d) => $d->outstanding());
            $other = (int) $owed->whereNull('sale_id')->sum(fn (Credit $d) => $d->outstanding());

            return [$c->name, Customer::TYPES[$c->type] ?? $c->type, $s['count'], $s['net'], $s['received'], $s['owing'], $onSales, $other, $onSales + $other, (int) $c->store_credit];
        })->sortBy([[3, 'desc'], [8, 'desc'], [0, 'asc']])->values()->all();

        $walkIn = $this->sum($bought->get(0, collect()));
        if ($walkIn['count'] || $walkIn['net']) {
            $rows[] = ['Walk-in Customer', '', $walkIn['count'], $walkIn['net'], $walkIn['received'], $walkIn['owing'], 0, 0, 0, 0];
        }

        $owedNow = (int) $debts->flatten(1)->sum(fn (Credit $d) => $d->outstanding());

        return [
            'cards' => [
                $this->card('Customers on file', Customer::count(), 'int', 'Salesmen included'),
                $this->card('Bought in these dates', $customers->keys()->intersect($bought->keys())->count(), 'int', 'Named customers'),
                $this->card('Total sales', $sum['net'], note: 'Walk-ins included, less returns'),
                $this->card('Owed to you now', $owedNow, note: 'All debts, as at today'),
                $this->card('Customers owing', $debts->count(), 'int'),
            ],
            'tables' => [
                $this->table('By customer', ['Customer' => 'text', 'Type' => 'text', 'Sales' => 'int', 'Bought' => 'money', 'Paid' => 'money', 'Owing on these' => 'money',
                    'Owes on all sales' => 'money', 'Other debts' => 'money', 'Owes now' => 'money', 'Store credit' => 'money'],
                    $rows, $rows ? $this->foot($rows, 'Total', [2, 3, 4, 5, 6, 7, 8, 9]) : null, 'Nobody bought in these dates and nobody owes.'),
            ],
            'notes' => ['Sales, bought, paid and “owing on these” cover the dates chosen. The columns after them are as at today.'],
        ];
    }

    private function productsReport(User $user, array $f): array
    {
        $sales = $this->sales($user, $f);
        $sum = $this->sum($sales);
        $products = $this->products($sales);
        $stock = Product::withTrashed()->pluck('stock', 'id');

        $rows = array_map(fn ($p) => [
            $p['name'], $p['category'], $p['units'], $p['unit'], $p['revenue'], $p['cost'], $p['revenue'] - $p['cost'],
            $p['revenue'] ? round(($p['revenue'] - $p['cost']) * 100 / $p['revenue'], 1) : 0,
            $p['product_id'] ? (float) ($stock[$p['product_id']] ?? 0) : null,
        ], $products);

        $categories = collect($products)->groupBy('category')->map(fn (Collection $r, $name) => [
            $name, (int) $r->sum('revenue'), (int) $r->sum('cost'), (int) ($r->sum('revenue') - $r->sum('cost')),
        ])->sortByDesc(1)->values()->all();

        return [
            'cards' => [
                $this->card('Items sold', count($products), 'int', 'Different products and services'),
                $this->card('Revenue', $sum['revenue'], note: 'Without VAT'),
                $this->card('Cost of goods', $sum['cost']),
                $this->card('Profit', $sum['profit']),
            ],
            'tables' => [
                $this->table('By product', ['Product' => 'text', 'Category' => 'text', 'Units sold' => 'number', 'Unit' => 'text', 'Revenue' => 'money',
                    'Cost' => 'money', 'Profit' => 'money', 'Margin %' => 'number', 'In stock now' => 'number'],
                    $rows, $rows ? $this->foot($rows, 'Total', [4, 5, 6]) : null, 'Nothing sold in these dates.'),
                $this->table('By category', ['Category' => 'text', 'Revenue' => 'money', 'Cost' => 'money', 'Profit' => 'money'],
                    $categories, $categories ? $this->foot($categories, 'Total', [1, 2, 3]) : null, 'Nothing sold.'),
            ],
            'notes' => $this->costNotes($sales),
        ];
    }

    private function staffReport(User $user, array $f): array
    {
        $everyone = $user->hasPermission('dashboard.view_all_team');
        $sales = $this->sales($user, $f); // already the user's own unless they may see the team's
        $sum = $this->sum($sales);
        [$start, $end] = $this->span($f);

        $collected = CreditPayment::whereBetween('paid_at', [$start, $end])
            ->when(! $everyone, fn ($q) => $q->where('user_id', $user->id))->get()->groupBy('user_id');
        $byUser = $sales->groupBy('user_id');
        $team = User::withTrashed()->with('role')->when(! $everyone, fn ($q) => $q->whereKey($user->id))->get()
            // Everyone working now, plus anyone gone who still has figures here.
            ->filter(fn (User $u) => (! $u->trashed() && $u->isActive()) || $byUser->has($u->id) || $collected->has($u->id));

        $rows = $team->map(function (User $u) use ($byUser, $collected) {
            $mine = $byUser->get($u->id, collect());
            $s = $this->sum($mine);

            return [$u->name, $u->role?->name, $s['count'], $s['net'], $s['count'] ? intdiv($s['net'] + intdiv($s['count'], 2), $s['count']) : 0,
                $s['discount'], $s['deducted'], $s['owing'], (int) $collected->get($u->id, collect())->sum('amount')];
        })->sortBy([[3, 'desc'], [0, 'asc']])->values()->all();

        $names = $team->pluck('name', 'id');
        $detail = $sales->sortBy([['at', 'asc'], ['id', 'asc']])->map(fn ($s) => [
            $s['number'], $this->date($s['day']), $names[$s['user_id']] ?? '—', $s['state'], $s['net'],
        ])->values()->all();

        $foot = $rows ? $this->foot($rows, 'Total', [2, 3, 5, 6, 7, 8]) : null;

        return [
            'cards' => [
                $this->card($everyone ? 'Team members' : 'Team member', count($rows), 'int'),
                $this->card('Transactions', $sum['count'], 'int'),
                $this->card('Total sales', $sum['net'], note: 'VAT included, less returns'),
                $this->card('Debts collected', (int) $collected->flatten(1)->sum('amount')),
                $this->card('Top seller', $sum['count'] ? $rows[0][0] : '—', 'text'),
            ],
            'tables' => [
                $this->table('By team member', ['Staff' => 'text', 'Role' => 'text', 'Transactions' => 'int', 'Total sales' => 'money', 'Average sale' => 'money',
                    'Discounts' => 'money', 'Returned or refunded' => 'money', 'Still owed' => 'money', 'Debts collected' => 'money'], $rows, $foot, 'No team members.'),
                $this->table('Each sale', ['Sale' => 'text', 'Date' => 'text', 'Staff' => 'text', 'Status' => 'text', 'Total' => 'money'],
                    $detail, $detail ? $this->foot($detail, 'Total', [4]) : null, 'No sales.', excelOnly: true),
            ],
            'notes' => [],
        ];
    }
}
