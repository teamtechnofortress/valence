<?php

namespace App\Services\Concerns;

use App\Models\CrateEntry;
use App\Models\DamagedStock;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchaseReturn;
use App\Models\Refund;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\StockCount;
use App\Models\Supply;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Inventory, Damaged Products and Purchases reports. */
trait StockReports
{
    /** Every way stock moves. Opening stock and figures typed straight onto a product are not movements. */
    private const MOVEMENTS = [
        'bought' => 'Bought', 'supplied' => 'From warehouse', 'sold' => 'Sold', 'back' => 'Returned by customers',
        'swap' => 'Replacements given', 'sent' => 'Sent back to suppliers', 'damaged' => 'Damaged', 'count' => 'Count corrections',
    ];

    private function inventoryReport(User $user, array $f): array
    {
        $fallback = (float) $this->settings->get($user->business_id, 'low_stock_threshold');
        $products = Product::with(['category', 'variants'])->orderBy('name')->get();

        // Stock as at the end date: what is on the shelf now, less everything that moved after that day.
        $today = Carbon::now($this->zone)->toDateString();
        $asAtNow = $f['to'] >= $today;
        $after = $asAtNow ? collect() : $this->movements(['from' => Carbon::parse($f['to'])->addDay()->toDateString(), 'to' => $today] + $f)->groupBy('product_id');
        $unsure = [];
        // Opening is the stock at the end of the day before the first date, worked out the same way.
        $opening = $this->stockValueAt($products, Carbon::parse($f['from'])->subDay()->toDateString(), $today, $f);

        $rows = $low = [];
        $value = $retail = $out = 0;
        foreach ($products as $p) {
            $back = (float) ($after[$p->id] ?? collect())->sum('qty');
            if ($back != 0 && $p->has_variants) {
                $unsure[] = $p->name;
                $back = 0;
            }
            $p->stock = round((float) $p->stock - $back, 3);
            $level = (float) $p->min_stock_level > 0 ? (float) $p->min_stock_level : $fallback;
            $state = match (true) {
                $p->status !== 'active' => 'Inactive',
                (float) $p->stock <= 0 => 'Out of stock',
                (float) $p->stock <= $level => 'Low stock',
                default => 'In stock',
            };
            // The same test as the dashboard and the Products page.
            if ($p->status === 'active' && (float) $p->stock <= $level) {
                $low[] = [$p->name, (float) $p->stock, $p->unit, $level, $state];
                $out += (float) $p->stock <= 0 ? 1 : 0;
            }
            foreach ($p->has_variants ? $p->variants : [null] as $v) {
                $stock = (float) ($v?->stock ?? $p->stock);
                $cost = (int) ($v?->cost ?? $p->cost);
                $worth = (int) round($stock * $cost);
                $value += $worth;
                $retail += (int) round($stock * (int) ($v?->selling_price ?? $p->selling_price));
                $rows[] = [$p->name.($v ? ' ('.$v->label().')' : ''), $p->category?->name ?? 'No category', $stock, $p->unit, $cost, $worth, $state];
            }
        }

        $moves = $this->movements($f);
        $names = Product::withTrashed()->get(['id', 'name', 'unit'])->keyBy('id');
        // One line per unit: crates and bottles are never added together.
        $byType = [];
        foreach (self::MOVEMENTS as $type => $label) {
            foreach ($moves->where('type', $type)->groupBy(fn ($m) => $names[$m['product_id']]->unit ?? '')->sortKeys() as $unit => $mine) {
                $byType[] = [$label, $unit, $mine->count(), (float) round($mine->where('qty', '>', 0)->sum('qty'), 3), (float) round(-$mine->where('qty', '<', 0)->sum('qty'), 3)];
            }
        }
        $byProduct = $moves->groupBy('product_id')->map(function (Collection $mine, $id) use ($names) {
            $row = [$names[$id]->name ?? 'Unknown', $names[$id]->unit ?? ''];
            foreach (array_keys(self::MOVEMENTS) as $type) {
                $row[] = (float) round($mine->where('type', $type)->sum('qty'), 3);
            }
            $row[] = (float) round($mine->sum('qty'), 3);

            return $row;
        })->sortBy(0)->values()->all();

        $detail = $moves->sortBy([['day', 'asc'], ['reference', 'asc']])->map(fn ($m) => [
            $this->date($m['day']), $names[$m['product_id']]->name ?? 'Unknown', self::MOVEMENTS[$m['type']], $m['qty'], $names[$m['product_id']]->unit ?? '', $m['reference'],
        ])->values()->all();

        return [
            'cards' => [
                $this->card('Products', $products->count(), 'int'),
                $this->card('Opening stock value', $opening, note: 'At cost, start of '.$this->date($f['from'])),
                $this->card('Closing stock value', $value, note: 'At cost, '.($asAtNow ? 'as at now' : 'end of '.$this->date($f['to']))),
                $this->card('Value at selling price', $retail),
                $this->card('Low stock', count($low), 'int', 'Including out of stock'),
                $this->card('Out of stock', $out, 'int'),
            ],
            'tables' => [
                $this->table('Stock on hand', ['Product' => 'text', 'Category' => 'text', 'On hand' => 'number', 'Unit' => 'text', 'Cost each' => 'money', 'Value at cost' => 'money', 'State' => 'text'],
                    $rows, $rows ? ['Total', null, null, null, null, $value, null] : null, 'No products yet.'),
                $this->table('Low stock', ['Product' => 'text', 'On hand' => 'number', 'Unit' => 'text', 'Minimum' => 'number', 'State' => 'text'],
                    $low, null, 'Nothing is low.'),
                $this->table('Movements by type', ['Movement' => 'text', 'Unit' => 'text', 'Lines' => 'int', 'In' => 'number', 'Out' => 'number'],
                    $byType, null, 'Nothing moved in these dates.'),
                $this->table('Movements by product', ['Product' => 'text', 'Unit' => 'text'] + array_fill_keys(array_values(self::MOVEMENTS), 'number') + ['Net change' => 'number'],
                    $byProduct, null, 'Nothing moved.'),
                $this->table('Each movement', ['Date' => 'text', 'Product' => 'text', 'Movement' => 'text', 'Quantity' => 'number', 'Unit' => 'text', 'Reference' => 'text'],
                    $detail, null, 'Nothing moved.', excelOnly: true),
            ],
            'notes' => array_filter([
                $asAtNow
                    ? 'Stock on hand and its value are as at now. The movements are for the dates chosen. Opening stock and figures typed straight onto a product are not listed as movements.'
                    : 'Stock on hand and its value are as they were at the end of '.$this->date($f['to']).', worked out from today\'s stock less what moved after that day, at today\'s cost prices. The movements are for the dates chosen. Opening stock and figures typed straight onto a product are not listed as movements, so before the figures were first entered this can be out.',
                $unsure ? 'Products with sizes are shown as they are now: '.implode(', ', $unsure).'.' : null,
            ]),
        ];
    }

    /** The value at cost of everything on the shelf at the end of $day: today's stock less what moved after that day. */
    private function stockValueAt(Collection $products, string $day, string $today, array $f): int
    {
        $after = $day >= $today ? collect() : $this->movements(['from' => Carbon::parse($day)->addDay()->toDateString(), 'to' => $today] + $f)->groupBy('product_id');
        $value = 0;
        foreach ($products as $p) {
            $back = $p->has_variants ? 0.0 : (float) ($after[$p->id] ?? collect())->sum('qty');
            foreach ($p->has_variants ? $p->variants : [null] as $v) {
                $stock = $v ? (float) $v->stock : (float) $p->stock - $back;
                $value += (int) round($stock * (int) ($v?->cost ?? $p->cost));
            }
        }

        return $value;
    }

    /** @return Collection<int, array{day: string, product_id: int, type: string, qty: float, reference: ?string}> */
    private function movements(array $f): Collection
    {
        [$start, $end] = $this->span($f);
        $moves = [];
        $add = function (string|Carbon $day, ?int $product, string $type, float $qty, ?string $reference) use (&$moves) {
            if ($product && round($qty, 3) != 0) {
                $day = $day instanceof Carbon ? $day->copy()->setTimezone($this->zone)->toDateString() : $day;
                $moves[] = ['day' => $day, 'product_id' => $product, 'type' => $type, 'qty' => round($qty, 3), 'reference' => $reference];
            }
        };

        // Imported past sales never touched stock. Cancelled and refunded ones did, and then gave it back.
        $sold = Sale::where('source', '!=', 'import')->whereBetween('sold_at', [$start, $end])->get(['id', 'number', 'sold_at'])->keyBy('id');
        foreach (SaleItem::whereIn('sale_id', $sold->keys())->get() as $i) {
            $add($sold[$i->sale_id]->sold_at, $i->product_id, 'sold', -(float) $i->base_units, $sold[$i->sale_id]->number);
        }
        foreach (SaleReturn::with('items')->whereBetween('returned_at', [$start, $end])->get() as $r) {
            foreach ($r->items as $i) {
                // A damaged drink never returns to the shelf; its replacement leaves it.
                $swap = $r->status === 'swapped';
                $add($r->returned_at, $i->product_id, $swap ? 'swap' : 'back', ($swap ? -1 : 1) * (float) $i->base_units, $r->number);
            }
        }
        foreach (Refund::with('sale.items')->whereBetween('refunded_at', [$start, $end])->get() as $r) {
            foreach ($r->sale->items as $i) {
                $add($r->refunded_at, $i->product_id, 'back', (float) $i->base_units, "Refund of {$r->sale->number}");
            }
        }

        $purchases = Purchase::whereDate('purchase_date', '>=', $f['from'])->whereDate('purchase_date', '<=', $f['to'])->get(['id', 'number', 'purchase_date'])->keyBy('id');
        foreach (PurchaseItem::whereIn('purchase_id', $purchases->keys())->get() as $i) {
            $add($purchases[$i->purchase_id]->purchase_date->toDateString(), $i->product_id, 'bought', (float) $i->base_units, $purchases[$i->purchase_id]->number);
        }
        foreach (PurchaseReturn::with('items.item')->whereBetween('returned_at', [$start, $end])->get() as $r) {
            foreach ($r->items as $i) {
                $add($r->returned_at, $i->item->product_id, 'sent', -(float) $i->quantity * $i->item->units_per_bulk, $r->number);
            }
        }
        foreach (Supply::with('items')->where('status', 'accepted')->whereBetween('decided_at', [$start, $end])->get() as $s) {
            foreach ($s->items as $i) {
                $add($s->decided_at, $i->product_id, 'supplied', (float) $i->base_units, $s->number);
            }
        }
        // A swap's damaged record is already counted as the replacement above.
        foreach (DamagedStock::approved()->whereNull('sale_return_id')->whereDate('damaged_on', '>=', $f['from'])->whereDate('damaged_on', '<=', $f['to'])->get() as $d) {
            $add($d->damaged_on->toDateString(), $d->product_id, 'damaged', -(float) $d->base_units, $d->number());
        }
        foreach (StockCount::with('items')->where('status', 'approved')->whereBetween('decided_at', [$start, $end])->get() as $c) {
            foreach ($c->items as $i) {
                $add($c->decided_at, $i->product_id, 'count', (float) $i->variance, $c->number);
            }
        }

        return collect($moves);
    }

    private function damagedReport(User $user, array $f): array
    {
        $records = DamagedStock::approved()->with(['user', 'saleReturn', 'supplier'])->whereDate('damaged_on', '>=', $f['from'])->whereDate('damaged_on', '<=', $f['to'])
            ->orderBy('damaged_on')->orderBy('id')->get();
        $units = Product::withTrashed()->pluck('unit', 'id');
        $quantity = fn (Collection $r) => (float) round($r->sum(fn (DamagedStock $d) => (float) $d->base_units), 3);
        $unit = fn (DamagedStock $d) => $units[$d->product_id] ?? '';
        // Quantities in different units are never added together.
        $oneUnit = fn (Collection $r) => $r->map($unit)->unique()->count() === 1 ? $quantity($r) : null;
        $quantities = $records->groupBy($unit)->sortKeys()->map(fn (Collection $r, $name) => trim($this->plain($quantity($r)).' '.$name))->implode(', ');
        $value = (int) $records->sum('value');

        $byProduct = $records->groupBy('name')->map(fn (Collection $r, $name) => [$name, $r->count(), $quantity($r), $unit($r->first()), (int) $r->sum('value')])
            ->sortByDesc(4)->values()->all();
        $byReason = $records->groupBy(fn (DamagedStock $d) => $d->reasonLabel().'|'.$unit($d))
            ->map(fn (Collection $r) => [$r->first()->reasonLabel(), $r->count(), $quantity($r), $unit($r->first()), (int) $r->sum('value')])
            ->sortByDesc(4)->values()->all();
        $detail = $records->map(fn (DamagedStock $d) => [$this->date($d->damaged_on->toDateString()), $d->number(),
            ($d->saleReturn ? "Swapped on {$d->saleReturn->number}" : 'Recorded in store').($d->sent_back_on ? ", sent back to {$d->supplier->name}" : ''), $d->name,
            $quantity(collect([$d])), $unit($d), $d->reasonLabel(), $d->user->name, $d->value])->all();

        // Damaged empties come from the crate ledger (spec Section 14).
        $crates = CrateEntry::with(['customer', 'crateType', 'user'])->where('crates_damaged', '>', 0)
            ->whereDate('entry_date', '>=', $f['from'])->whereDate('entry_date', '<=', $f['to'])->orderBy('entry_date')->orderBy('id')->get();
        $broken = (int) $crates->sum('crates_damaged');
        $crateRows = $crates->map(fn (CrateEntry $e) => [$this->date($e->entry_date), $e->customer->name, $e->crateType->name, $e->crates_damaged, $e->user->name, $e->note])->all();

        return [
            'cards' => [
                $this->card('Damaged records', $records->count(), 'int', 'Drinks'),
                $this->card('Quantity damaged', $quantities ?: '0', 'text'),
                $this->card('Value lost', $value, note: 'At cost'),
                $this->card('Damaged crates', $broken, 'int', 'Empties returned damaged'),
            ],
            'tables' => [
                $this->table('Damaged drinks by product', ['Product' => 'text', 'Records' => 'int', 'Quantity' => 'number', 'Unit' => 'text', 'Value lost' => 'money'],
                    $byProduct, $byProduct ? ['Total', $records->count(), $oneUnit($records), null, $value] : null, 'No damaged drinks in these dates.'),
                $this->table('Damaged drinks by reason', ['Reason' => 'text', 'Records' => 'int', 'Quantity' => 'number', 'Unit' => 'text', 'Value lost' => 'money'],
                    $byReason, $byReason ? ['Total', $records->count(), $oneUnit($records), null, $value] : null, 'No damaged drinks.'),
                $this->table('Each damaged record', ['Date' => 'text', 'Number' => 'text', 'How' => 'text', 'Product' => 'text', 'Quantity' => 'number', 'Unit' => 'text', 'Reason' => 'text', 'Recorded by' => 'text', 'Value' => 'money'],
                    $detail, $detail ? ['Total', null, null, null, $oneUnit($records), null, null, null, $value] : null, 'No damaged drinks.'),
                $this->table('Damaged crates', ['Date' => 'text', 'Customer' => 'text', 'Crate type' => 'text', 'Crates' => 'int', 'Recorded by' => 'text', 'Note' => 'text'],
                    $crateRows, $crateRows ? ['Total', null, null, $broken, null, null] : null, 'No damaged crates in these dates.'),
            ],
            'notes' => $broken ? ['Damaged crates are counted, not priced: no cost is recorded for an empty crate.'] : [],
        ];
    }

    private function purchasesReport(User $user, array $f): array
    {
        $purchases = Purchase::with('supplier')->whereDate('purchase_date', '>=', $f['from'])->whereDate('purchase_date', '<=', $f['to'])
            ->when($f['supplier'], fn ($q, $id) => $q->where('supplier_id', $id))
            ->when($f['status'], fn ($q, $status) => $q->withPaymentStatus($status))
            ->orderBy('purchase_date')->orderBy('id')->get();

        // One shape for every grouping: count, value kept, paid, still to pay, owed back to us.
        $figures = fn (Collection $r) => [$r->count(), (int) $r->sum(fn (Purchase $p) => $p->netTotal()), (int) $r->sum('amount_paid'),
            (int) $r->sum(fn (Purchase $p) => max(0, $p->balance())), (int) $r->sum(fn (Purchase $p) => max(0, -$p->balance()))];
        $columns = ['Purchases' => 'int', 'Value' => 'money', 'Paid' => 'money', 'Balance due' => 'money', 'Supplier owes you' => 'money'];

        $long = Carbon::parse($f['from'])->diffInDays(Carbon::parse($f['to'])) > 62;
        $bySupplier = $purchases->groupBy('supplier_id')->map(fn (Collection $r) => [$r->first()->supplier->name, ...$figures($r)])->sortByDesc(2)->values()->all();
        $byStatus = collect(Purchase::STATUSES)->map(fn ($label, $key) => [$label, ...$figures($purchases->filter(fn (Purchase $p) => $p->paymentStatus() === $key))])
            ->filter(fn ($row) => $row[1] > 0)->values()->all();
        $byPeriod = $purchases->groupBy(fn (Purchase $p) => $p->purchase_date->format($long ? 'Y-m' : 'Y-m-d'))
            ->map(fn (Collection $r, $key) => [$long ? Carbon::parse($key.'-01')->format('F Y') : $this->date($key), ...$figures($r)])->values()->all();
        $detail = $purchases->map(fn (Purchase $p) => [$p->number, $this->date($p->purchase_date->toDateString()), $p->supplier->name, $p->invoice_no,
            Purchase::STATUSES[$p->paymentStatus()], $p->total, $p->returned_total, $p->netTotal(), $p->amount_paid, $p->balance()])->all();

        [$count, $value, $paid, $due, $theirs] = $figures($purchases);
        $foot = fn (array $rows) => $rows ? $this->foot($rows, 'Total', [1, 2, 3, 4, 5]) : null;

        return [
            'cards' => [
                $this->card('Purchases', $count, 'int'),
                $this->card('Total value', $value, note: 'Less anything sent back'),
                $this->card('Total paid', $paid, note: 'Paid so far on these'),
                $this->card('Balance due', $due, note: $theirs ? 'Suppliers owe you '.money($theirs) : null),
                $this->card('Sent back', (int) $purchases->sum('returned_total')),
            ],
            'tables' => [
                $this->table('By supplier', ['Supplier' => 'text'] + $columns, $bySupplier, $foot($bySupplier), 'No purchases in these dates.'),
                $this->table('By payment status', ['Status' => 'text'] + $columns, $byStatus, $foot($byStatus), 'No purchases.'),
                $this->table($long ? 'By month' : 'By day', [$long ? 'Month' : 'Date' => 'text'] + $columns, $byPeriod, $foot($byPeriod), 'No purchases.'),
                $this->table('Each purchase', ['Purchase' => 'text', 'Date' => 'text', 'Supplier' => 'text', 'Invoice' => 'text', 'Status' => 'text',
                    'Total' => 'money', 'Sent back' => 'money', 'Value' => 'money', 'Paid' => 'money', 'Balance' => 'money'],
                    $detail, $detail ? $this->foot($detail, 'Total', [5, 6, 7, 8, 9]) : null, 'No purchases.', excelOnly: true),
            ],
            'notes' => [],
        ];
    }
}
