<?php

namespace App\Http\Controllers;

use App\Models\PriceChange;
use App\Models\Product;
use App\Models\PurchaseItem;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Current and earlier prices of every product. */
class PriceOverviewController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $products = Product::with('variants')
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%")))
            ->orderBy('name')->get();
        $key = fn ($row) => $row->product_id.':'.$row->product_variant_id;
        $changes = PriceChange::whereColumn('old_cost', '!=', 'new_cost')->whereIn('product_id', $products->modelKeys())
            ->latest('id')->get()->groupBy($key);
        $bought = $this->purchases($products->modelKeys())->groupBy($key);

        $rows = $products->flatMap(function (Product $product) use ($changes, $bought) {
            $variants = $product->has_variants ? $product->variants : collect([null]);

            return $variants->map(function ($variant) use ($product, $changes, $bought) {
                $at = $product->id.':'.$variant?->id;
                $current = (int) ($variant?->cost ?? $product->cost);
                $change = $changes->get($at)?->first(fn (PriceChange $c) => $c->old_cost > 0);
                // Prices changed before this was kept are still on the purchases.
                $earlier = $change ? null : $bought->get($at)?->first(fn (PurchaseItem $i) => $this->perUnit($i) > 0 && $this->perUnit($i) !== $current);
                $previous = $change?->old_cost ?? ($earlier ? $this->perUnit($earlier) : null);

                return [
                    'product' => $product,
                    'name' => $variant ? "{$product->name} ({$variant->label()})" : $product->name,
                    'previous' => $previous,
                    'current' => $current,
                    'selling' => (int) ($variant?->selling_price ?? $product->selling_price),
                    'changed' => $change?->created_at,
                    'last' => $bought->get($at)?->first(),
                ];
            });
        });

        return view('prices.index', ['rows' => $rows, 'search' => $search]);
    }

    public function show(Product $product): View
    {
        return view('prices.show', [
            'product' => $product,
            'variants' => $product->variants->keyBy('id'),
            'changes' => PriceChange::with('user')->where('product_id', $product->id)->latest('id')->get(),
            'purchases' => $this->purchases([$product->id]),
        ]);
    }

    /**
     * @param  list<int>  $productIds
     * @return Collection<int, PurchaseItem> newest purchase first
     */
    private function purchases(array $productIds): Collection
    {
        return PurchaseItem::with('purchase.supplier')->whereIn('product_id', $productIds)->get()
            ->filter(fn (PurchaseItem $item) => $item->purchase !== null)
            ->sortBy([fn ($a, $b) => [$b->purchase->purchase_date, $b->id] <=> [$a->purchase->purchase_date, $a->id]])
            ->values();
    }

    /** What one stock unit cost on that purchase, in kobo. */
    private function perUnit(PurchaseItem $item): int
    {
        return (int) round($item->unit_cost / max(1, (int) $item->units_per_bulk));
    }
}
