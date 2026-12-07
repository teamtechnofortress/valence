<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockCount;
use App\Services\ActivityLogger;
use App\Services\Settings;
use App\Services\StockCounts;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Stock Count (/stock-reconciliation/create) and approval (/stock-adjustments) — spec Section 9. */
class StockCountController extends Controller
{
    public function __construct(private StockCounts $counts, private Settings $settings) {}

    public function create(Request $request)
    {
        return view('stock.count', [
            'sheet' => $this->counts->sheet(),
            'draft' => $draft = $this->counts->draft($request->user()),
            'drafted' => $draft?->items->keyBy->key() ?? collect(),
            'waiting' => array_flip($this->counts->waiting()),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request)
    {
        $v = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'action' => ['required', 'in:draft,save'],
            'counted' => ['required', 'array'],
            'counted.*' => ['nullable', 'string', 'max:20'],
            'note' => ['nullable', 'string', 'max:500'],
        ]) + ['note' => null];
        $count = $this->counts->save($request->user(), $v, $v['action'] === 'save');

        if ($count->status === 'draft') {
            return redirect()->route('stock.reconcile')->with('success', 'Draft saved. Nothing has changed in stock.');
        }
        $message = $count->status === 'approved'
            ? "{$count->number} was below the limit set in Settings and has been applied."
            : "{$count->number} saved and waiting for approval. Stock has not changed.";
        $to = $request->user()->hasPermission('stock_adjustments.view')
            ? route('stock.adjustments.show', $count) : route('stock.reconcile');

        return redirect($to)->with('success', $message);
    }

    public function discard(Request $request)
    {
        $this->counts->discard($request->user());
        ActivityLogger::log('delete', 'Stock Adjustments', 'Cleared a saved stock count draft');

        return redirect()->route('stock.reconcile')->with('success', 'Draft cleared.');
    }

    public function index(Request $request)
    {
        $status = $request->query('status');
        $status = is_string($status) && isset(StockCount::STATUSES[$status]) ? $status : 'pending';

        return view('stock.adjustments', [
            'counts' => StockCount::with(['counter', 'decider'])->withCount('items')
                ->withCount(['items as different_count' => fn ($q) => $q->where('variance', '!=', 0)])
                ->where('status', $status)->orderByDesc('id')->paginate(25)->withQueryString(),
            'status' => $status,
            'totals' => StockCount::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
        ]);
    }

    public function show(StockCount $count)
    {
        abort_if($count->status === 'draft', 404);
        $count->load(['items', 'counter', 'decider']);

        // What is on the shelf now, which may have moved since the count.
        $products = Product::withTrashed()->whereIn('id', $count->items->pluck('product_id'))->pluck('stock', 'id');
        $variants = ProductVariant::whereIn('id', $count->items->pluck('product_variant_id')->filter())->pluck('stock', 'id');
        $now = $count->items->mapWithKeys(fn ($i) => [$i->id => (float) ($i->product_variant_id ? $variants[$i->product_variant_id] ?? 0 : $products[$i->product_id] ?? 0)]);

        return view('stock.show', ['count' => $count, 'now' => $now]);
    }

    public function approve(Request $request, StockCount $count)
    {
        $this->counts->approve($request->user(), $count);

        return redirect()->route('stock.adjustments.show', $count)->with('success', "{$count->number} approved. Stock has been updated.");
    }

    public function reject(Request $request, StockCount $count)
    {
        $v = $request->validate(['why' => ['nullable', 'string', 'max:500']]) + ['why' => null];
        $this->counts->reject($request->user(), $count, $v['why']);

        return redirect()->route('stock.adjustments.show', $count)->with('success', "{$count->number} rejected. Stock is unchanged.");
    }
}
