<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\HeldLoad;
use App\Models\Sale;
use App\Services\Returns;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Unsold drinks kept aside for salesmen, on the phone: the website's rules laid out as JSON. */
class HeldLoadController extends Controller
{
    public function list(): JsonResponse
    {
        $loads = HeldLoad::with(['sale', 'customer'])->whereRaw('quantity - stocked_quantity - sold_quantity > 0')
            ->orderBy('held_at')->orderBy('id')->get();

        return response()->json(['data' => $loads->map(fn (HeldLoad $load) => [
            'id' => $load->id,
            'customer' => $load->customer?->name ?? 'Walk-in Customer',
            'sale' => $load->sale?->number,
            'name' => $load->name,
            'remaining' => $load->remaining(),
            'value' => money($load->remainingValue()),
            'held' => fmt_datetime($load->held_at),
        ])->values()]);
    }

    public function release(Request $request, HeldLoad $heldLoad, Returns $service): JsonResponse
    {
        $v = $request->validate([
            'action' => ['required', 'in:stock,sold'],
            'qty' => ['nullable', 'string', 'max:12'],
            'token' => ['nullable', 'string', 'max:64'],
        ]);

        $service->release($request->user(), $heldLoad, $v['action'], $v['qty'] ?? null, $v['token'] ?? (string) Str::uuid());

        return response()->json(['message' => $v['action'] === 'stock'
            ? "{$heldLoad->name} is back in stock and the debt or wallet is corrected."
            : "{$heldLoad->name} marked as sold. The debt stays until he pays it."]);
    }

    /** Recent sales to pick from when holding unsold drinks. */
    public function sales(Request $request): JsonResponse
    {
        $term = Str::limit(trim($request->string('q')->value()), 100, '');
        $sales = Sale::query()->with(['customer', 'credit'])
            ->where('status', 'completed')->where('source', '!=', 'import')
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('number', 'like', "%{$term}%")
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$term}%")->orWhere('phone', 'like', "%{$term}%"))))
            ->orderByDesc('sold_at')->orderByDesc('id')->limit(20)->get();

        return response()->json(['data' => $sales->map(fn (Sale $sale) => [
            'id' => $sale->id,
            'number' => $sale->number,
            'customer' => $sale->customer?->name ?? 'Walk-in Customer',
            'date' => fmt_datetime($sale->sold_at),
            'total' => money($sale->netTotal()),
            'owing' => $sale->credit?->outstanding() > 0 ? money($sale->credit->outstanding()) : '',
        ])->values()]);
    }

    /** What can still be held from one sale. */
    public function items(Sale $sale): JsonResponse
    {
        $sale->load(['items', 'heldLoads']);

        return response()->json([
            'number' => $sale->number,
            'customer' => $sale->customer?->name ?? 'Walk-in Customer',
            'items' => $sale->items->map(function ($item) use ($sale) {
                $held = $sale->heldLoads->where('sale_item_id', $item->id)->sum(fn (HeldLoad $h) => $h->remainingMilli()) / 1000;

                return [
                    'id' => $item->id,
                    'name' => $item->name,
                    'sold' => (string) (float) $item->quantity,
                    'left' => (string) max(0, (float) $item->quantity - (float) $item->returned_quantity - $held),
                ];
            })->values(),
        ]);
    }

    public function hold(Request $request, Returns $service): JsonResponse
    {
        $v = $request->validate([
            'sale' => ['required', 'integer'],
            'qty' => ['required', 'array', 'max:200'],
        ]);

        $held = $service->hold($request->user(), Sale::findOrFail($v['sale']), $v);

        return response()->json(['message' => 'Kept aside for the salesman. Stock and debt are unchanged.', 'count' => $held->count()], 201);
    }
}
