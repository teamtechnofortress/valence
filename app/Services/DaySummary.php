<?php

namespace App\Services;

use App\Models\Credit;
use App\Models\DamagedStock;
use App\Models\Product;
use App\Models\PurchaseItem;
use App\Models\PurchaseReturn;
use App\Models\Refund;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\Supply;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Everything that happened today, in the client's own list: money in, owed by salesman,
 * goods returned, goods received, bad goods sent back, expenses, discounts and closing stock.
 * One card each, for those who see the whole team's figures.
 */
class DaySummary
{
    public function __construct(private Expenses $expenses) {}

    /**
     * @param  array{0: Carbon, 1: Carbon}  $today  in the business's timezone
     * @param  ?array  $money  the dashboard's money figures
     * @return list<array{key: string, title: string, value: int, note: string, rows: array, empty: string, route: string}>
     */
    public function for(User $user, array $today, ?array $money): array
    {
        if (! $user->hasPermission('dashboard.view_all_team')) {
            return [];
        }
        $span = [$today[0]->copy()->utc(), $today[1]->copy()->utc()];
        $day = $today[0]->toDateString();

        return array_values(array_filter([
            $money ? $this->moneyIn($money) : null,
            $user->hasPermission('credits.view') ? $this->owed() : null,
            $money ? $this->returned($span) : null,
            $user->hasPermission('purchases.view') ? $this->received($span, $day) : null,
            $user->hasPermission('purchases.view') ? $this->sentBack($span, $day) : null,
            $user->hasPermission('expenses.view') ? $this->spent($day) : null,
            $user->hasPermission('sales.view') ? $this->discounts($user, $span, $today[0]->timezone->getName()) : null,
            $user->hasPermission('products.view') && $user->hasPermission('reports.view') ? $this->closingStock() : null,
        ]));
    }

    private function moneyIn(array $money): array
    {
        $today = $money['today'];

        return $this->card('money_in', 'Money in today', $today['in'],
            $today['out'] ? money($today['out']).' given back, '.money($today['received']).' kept' : 'Sales and debt payments',
            $money['todayMethods']->map(fn ($m) => $this->row($m['label'], null, $m['amount']))->all(),
            'No money has come in today.', 'sales.index');
    }

    /** Who has to bring the money in, and how much. */
    private function owed(): array
    {
        $credits = Credit::with(['customer.salesman', 'driver'])->where('status', '!=', 'cancelled')
            ->whereRaw('amount_owed - amount_paid - amount_returned > 0')->get();
        $sum = fn (Collection $c) => (int) $c->sum(fn (Credit $credit) => $credit->outstanding());

        // Unpaid at delivery is on the driver; otherwise on the customer's salesman. Same name, same person.
        $who = fn (Credit $c) => $c->driver?->name
            ?? ($c->customer?->isSalesman() ? $c->customer->name : $c->customer?->salesman?->name);

        $rows = $credits->groupBy(fn (Credit $c) => mb_strtolower(trim((string) $who($c))))
            ->map(function (Collection $mine, $key) use ($sum, $who) {
                $name = $who($mine->first()) ?? 'No salesman';
                [$own, $theirs] = $mine->partition(fn (Credit $c) => $c->customer?->isSalesman());
                $customers = $theirs->pluck('customer_id')->unique()->count();
                $detail = array_filter([
                    $customers ? $customers.' '.str('customer')->plural($customers).($customers === 1 ? ' owes ' : ' owe ').money($sum($theirs)) : null,
                    $own->isNotEmpty() ? 'own debt '.money($sum($own)) : null,
                ]);

                return $this->row($name, implode(', ', $detail), $sum($mine)) + ['last' => $name === 'No salesman'];
            })->sortBy([['last', 'asc'], ['value', 'desc']])->values()->all();

        return $this->card('owed', 'Owed, by salesman', $sum($credits), 'Everything still unpaid', $rows, 'Nobody owes you anything.', 'credits.index');
    }

    /** Goods customers brought back today: returns (not damaged swaps) and refunded sales. */
    private function returned(array $span): array
    {
        $lines = collect();
        $returns = SaleReturn::with(['items', 'customer'])->whereBetween('returned_at', $span)->where('status', '!=', 'swapped')->get();
        foreach ($returns as $return) {
            $lines = $lines->concat($this->spread($return->items->map(fn ($i) => [$i->name, (float) $i->quantity, (int) $i->value])->all(), (int) $return->value));
        }
        foreach (Refund::with('sale.items')->whereBetween('refunded_at', $span)->get() as $refund) {
            $items = $refund->sale->items->map(function ($i) {
                $left = (float) $i->quantity - (float) $i->returned_quantity;

                return [$i->name, $left, (int) round($i->line_total * $left / max(0.001, (float) $i->quantity))];
            })->filter(fn ($line) => $line[1] > 0)->values()->all();
            $lines = $lines->concat($this->spread($items, $refund->sale->netTotal()));
        }

        return $this->card('returned', 'Products returned today', (int) $lines->sum(2), 'By customers', $this->byName($lines),
            'Nothing was returned today.', 'sales.returns');
    }

    /** Bought from a supplier (dated today) and warehouse supplies accepted today. */
    private function received(array $span, string $day): array
    {
        $bought = PurchaseItem::whereHas('purchase', fn ($q) => $q->whereDate('purchase_date', $day))->with('purchase')->get();
        $supplies = Supply::with('items')->where('status', 'accepted')->whereBetween('decided_at', $span)->get();
        $lines = $bought->concat($supplies->flatMap->items)
            ->map(fn ($i) => [$i->name.' · '.$i->unit, (float) $i->quantity, (int) $i->line_total]);

        $tax = (int) $bought->pluck('purchase')->unique('id')->sum('tax');
        $excise = (int) $bought->pluck('purchase')->unique('id')->sum('excise');
        $rows = $this->byName($lines);
        if ($excise) {
            $rows[] = $this->row('Excise duty on purchases', null, $excise);
        }
        if ($tax) {
            $rows[] = $this->row('Tax on purchases', null, $tax);
        }

        return $this->card('received', 'Products received today', (int) $lines->sum(2) + $excise + $tax, 'At cost', $rows,
            'Nothing was received today.', 'purchases.index');
    }

    private function sentBack(array $span, string $day): array
    {
        $returns = PurchaseReturn::with(['items.item.purchase.supplier'])->whereBetween('returned_at', $span)
            ->whereIn('reason', ['damaged', 'expired'])->get();
        $lines = collect();
        foreach ($returns as $return) {
            $lines = $lines->concat($this->spread($return->items->map(fn ($i) => [
                $i->item->name.' · '.$i->item->unit.' · '.$i->item->purchase->supplier->name,
                (float) $i->quantity,
                (int) round($i->item->line_total * (float) $i->quantity / (float) $i->item->quantity),
            ])->all(), (int) $return->value));
        }
        // And drinks from the damaged pile marked as sent back today (at cost).
        $lines = $lines->concat(DamagedStock::with('supplier')->whereDate('sent_back_on', $day)->get()
            ->map(fn (DamagedStock $d) => [$d->name.' · '.$d->unit.' · '.$d->supplier->name, (float) $d->quantity, (int) $d->value]));
        $broken = (int) DamagedStock::approved()->whereDate('damaged_on', $day)->whereNull('sent_back_on')->sum('value');

        return $this->card('sent_back', 'Bad products returned to NBC today', (int) $lines->sum(2),
            $broken ? 'Also '.money($broken).' recorded as damaged in the store today' : 'Damaged or expired, sent back to the supplier',
            $this->byName($lines), 'Nothing was sent back today.', 'damaged.index');
    }

    private function spent(string $day): array
    {
        $expenses = $this->expenses->query($day, $day)->orderByDesc('amount')->orderBy('id')->get();

        return $this->card('spent', 'Expenses today', (int) $expenses->sum('amount'), $expenses->count().' '.str('expense')->plural($expenses->count()),
            $expenses->map(fn ($e) => $this->row($e->note ?: $e->category, $e->note ? $e->category : null, (int) $e->amount))->all(),
            'No expenses today.', 'expenses.index');
    }

    /** What was taken off the company price today, sale by sale. Same rule as the Discounts report: a later return takes its share back. */
    private function discounts(User $user, array $span, string $zone): array
    {
        $sales = Sale::query()->visibleTo($user)->where('sold_at', '>=', $span[0])->where('sold_at', '<=', $span[1])
            ->with([...SaleDays::RELATIONS, 'customer'])->orderBy('sold_at')->orderBy('id')->get();

        $rows = [];
        foreach ($sales as $sale) {
            $off = (int) collect(SaleDays::of($sale, $zone))->filter(fn ($e) => $e['at']->between(...$span))->sum('discount');
            if ($off !== 0) {
                $rows[] = $this->row($sale->number, ($sale->customer?->name ?? 'Walk-in Customer').' · sold for '.money($sale->total), $off);
            }
        }
        usort($rows, fn ($a, $b) => $b['value'] <=> $a['value']);

        return $this->card('discounts', 'Discounts given today', array_sum(array_column($rows, 'value')),
            $rows ? count($rows).' '.str('sale')->plural(count($rows)).' with a discount' : 'Taken off the company price',
            $rows, 'No discounts were given today.', ...($user->hasPermission('reports.view') ? ['reports.show', ['report' => 'discounts']] : ['sales.index']));
    }

    /** Stock on hand now, at cost: the same figure as the Inventory Report. */
    private function closingStock(): array
    {
        $rows = [];
        $total = $uncosted = 0;
        foreach (Product::with(['variants', 'bulkPrices'])->orderBy('name')->get() as $p) {
            $tier = $p->bulkPrices->sortByDesc('units_per_bulk')->first();
            foreach ($p->has_variants ? $p->variants : [null] as $v) {
                $stock = (float) ($v?->stock ?? $p->stock);
                $cost = (int) ($v?->cost ?? $p->cost);
                if ($stock == 0) {
                    continue;
                }
                $value = (int) round($stock * $cost);
                $total += $value;
                $uncosted += $cost === 0 ? 1 : 0;
                $rows[] = $this->row($p->name.($v ? ' ('.$v->label().')' : ''),
                    DashboardStats::inCases($stock, $p->unit, $tier?->bulk_unit, (int) $tier?->units_per_bulk), $value);
            }
        }

        return $this->card('stock', 'Closing stock', $total,
            $uncosted ? "At cost. {$uncosted} ".str('line')->plural($uncosted).' with no cost price count as zero' : 'At cost, as it stands now',
            $rows, 'No stock on hand.', 'products.index');
    }

    /** Shares a document's real value (after discount and tax) over its lines, to the kobo. */
    private function spread(array $lines, int $total): array
    {
        $gross = array_sum(array_column($lines, 2));
        $left = $total;
        foreach ($lines as $n => $line) {
            $lines[$n][2] = $n === array_key_last($lines) ? $left : ($gross ? (int) round($line[2] * $total / $gross) : 0);
            $left -= $lines[$n][2];
        }

        return $lines;
    }

    /** One row for each product, biggest value first. Lines are [name, quantity, value]. */
    private function byName(Collection $lines): array
    {
        return $lines->groupBy(0)->map(fn (Collection $mine, $name) => $this->row(
            $name, 'Quantity '.rtrim(rtrim(number_format($mine->sum(1), 3, '.', ','), '0'), '.'), (int) $mine->sum(2),
        ))->sortByDesc('value')->values()->all();
    }

    private function row(string $name, ?string $detail, int $value): array
    {
        return compact('name', 'detail', 'value');
    }

    private function card(string $key, string $title, int $value, string $note, array $rows, string $empty, string $route, array $params = []): array
    {
        return compact('key', 'title', 'value', 'note', 'rows', 'empty', 'route', 'params');
    }
}
