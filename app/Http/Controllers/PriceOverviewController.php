<?php

namespace App\Http\Controllers;

use App\Models\PriceChange;
use App\Models\Product;
use App\Models\PurchaseItem;
use App\Services\ActivityLogger;
use App\Support\Xlsx;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Current and earlier prices of every product, and every order they were paid on. */
class PriceOverviewController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q'));

        return view('prices.index', ['rows' => $this->overview($search), 'search' => $search]);
    }

    public function orders(Request $request): View
    {
        $product = $request->integer('product') ?: null;

        return view('prices.orders', [
            'orders' => $this->orders_for($product ? [$product] : null),
            'products' => Product::orderBy('name')->get(['id', 'name', 'sku']),
            'product' => $product,
        ]);
    }

    /** Owner only: forgets every earlier price. Current costs and selling prices stay as they are. */
    public function clear(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isOwner(), 403, 'Only the Owner can clear the price history.');
        $count = PriceChange::query()->delete();
        ActivityLogger::log('delete', 'Purchases', "Cleared the price history ({$count} entries)", $request->user());

        return redirect()->route('prices.index')->with('success', 'The price history was cleared.');
    }

    public function show(Product $product): View
    {
        return view('prices.show', [
            'product' => $product,
            'variants' => $product->variants->keyBy('id'),
            'changes' => PriceChange::with('user')->where('product_id', $product->id)->latest('id')->get(),
            'orders' => $this->orders_for([$product->id]),
        ]);
    }

    public function export(Request $request)
    {
        $bold = fn (string $text) => [$text, Xlsx::BOLD];
        $money = fn (?int $kobo) => $kobo === null ? [''] : [$kobo / 100, Xlsx::MONEY];
        $day = fn ($date) => [$date ? $date->toDateString() : ''];

        $overview = [array_map($bold, ['SKU', 'Product name', 'Category', 'Unit', 'Previous price (₦)', 'Latest price (₦)', 'Change (₦)', 'Change (%)', 'Latest price date'])];
        foreach ($this->overview('') as $row) {
            $overview[] = [[$row['product']->sku], [$row['name']], [$row['product']->category?->name ?? ''], [$row['product']->unit],
                $money($row['previous']), $money($row['current']), $money($row['previous'] === null ? null : $row['current'] - $row['previous']),
                [$row['percent'] === null ? '' : $row['percent']], $day($row['since'])];
        }
        $every = [array_map($bold, ['Order date', 'SKU', 'Product name', 'Supplier', 'Quantity bought', 'Unit price paid (₦)', 'Total paid (₦)', 'Price change note'])];
        foreach ($this->orders_for(null) as $order) {
            $every[] = [$day($order['date']), [$order['item']->product?->sku ?? ''], [$order['name']], [$order['item']->purchase->supplier->name],
                [(float) $order['item']->quantity], $money($order['item']->unit_cost), $money($order['item']->line_total), [$order['note']]];
        }
        ActivityLogger::log('export', 'Purchases', 'Exported the product price overview as Excel', $request->user());

        return response(Xlsx::build(['Product Overview' => $overview, 'Every Order' => $every]), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="product-price-overview.xlsx"',
        ]);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function overview(string $search): Collection
    {
        $products = Product::with(['variants', 'category'])
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%")))
            ->orderBy('name')->get();
        $key = fn ($row) => $row->product_id.':'.$row->product_variant_id;
        $changes = PriceChange::whereColumn('old_cost', '!=', 'new_cost')->whereIn('product_id', $products->modelKeys())
            ->latest('id')->get()->groupBy($key);
        $bought = $this->orders_for($products->modelKeys())->groupBy(fn ($order) => $key($order['item']));

        return $products->flatMap(function (Product $product) use ($changes, $bought) {
            $variants = $product->has_variants ? $product->variants : collect([null]);

            return $variants->map(function ($variant) use ($product, $changes, $bought) {
                $at = $product->id.':'.$variant?->id;
                $current = (int) ($variant?->cost ?? $product->cost);
                $change = $changes->get($at)?->first(fn (PriceChange $c) => $c->old_cost > 0);
                $orders = $bought->get($at, collect());
                // Prices changed before this was kept are still on the orders.
                $earlier = $change ? null : $orders->first(fn ($o) => $this->perUnit($o['item']) > 0 && $this->perUnit($o['item']) !== $current);
                $previous = $change?->old_cost ?? ($earlier ? $this->perUnit($earlier['item']) : null);

                return [
                    'product' => $product,
                    'name' => $variant ? "{$product->name} ({$variant->label()})" : $product->name,
                    'previous' => $previous,
                    'current' => $current,
                    'percent' => $previous ? round(($current - $previous) * 100 / $previous, 1) : null,
                    'selling' => (int) ($variant?->selling_price ?? $product->selling_price),
                    'since' => $change?->created_at ?? $orders->first()['date'] ?? null,
                    'last' => $orders->first()['item'] ?? null,
                ];
            });
        });
    }

    /**
     * One row for every order line, newest first, each noted against the order before it.
     *
     * @param  list<int>|null  $productIds  null for every product
     * @return Collection<int, array{item: PurchaseItem, date: Carbon, name: string, note: string}>
     */
    private function orders_for(?array $productIds): Collection
    {
        $items = PurchaseItem::with(['purchase.supplier', 'product', 'variant'])
            ->when($productIds !== null, fn ($q) => $q->whereIn('product_id', $productIds))->get()
            ->filter(fn (PurchaseItem $item) => $item->purchase !== null)
            ->sortBy(fn (PurchaseItem $item) => $item->purchase->purchase_date->toDateString().sprintf('%012d', $item->id));

        $last = [];
        $orders = $items->map(function (PurchaseItem $item) use (&$last) {
            $at = $item->product_id.':'.$item->product_variant_id;
            $now = $this->perUnit($item);
            $before = $last[$at] ?? null;
            $last[$at] = $now;

            return [
                'item' => $item,
                'date' => $item->purchase->purchase_date,
                'name' => ($item->product?->name ?? $item->name).($item->variant ? " ({$item->variant->label()})" : ''),
                'note' => match (true) {
                    $before === null => 'First order',
                    $now > $before => 'Increased',
                    $now < $before => 'Reduced',
                    default => 'No change',
                },
            ];
        });

        return $orders->reverse()->values();
    }

    /** What one stock unit cost on that order, in kobo. */
    private function perUnit(PurchaseItem $item): int
    {
        return (int) round($item->unit_cost / max(1, (int) $item->units_per_bulk));
    }
}
