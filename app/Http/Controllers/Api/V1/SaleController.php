<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\SalesController;
use App\Http\Resources\SaleResource;
use App\Models\Sale;
use App\Services\Refunds;
use App\Services\Slips;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Sales History on the phone: the same filters, visibility and refund rules as the website. */
class SaleController extends SalesController
{
    public function list(Request $request): JsonResponse
    {
        [$tab, $filters, $invalid] = $this->filters($request);
        if ($invalid) {
            throw ValidationException::withMessages(['filters' => 'Check the dates and amounts.']);
        }
        $query = $this->filtered($request, $tab, $filters);
        $stats = $tab === 'overview' && $request->user()->hasPermission('sales.view_overview') ? $this->stats($query) : null;

        $sales = $this->ordered($query, $tab)->with(['customer', 'user', 'payments'])->paginate(25);

        return SaleResource::collection($sales)->additional([
            'stats' => $stats ? ['total' => money($stats['total']), 'count' => $stats['count'], 'items' => round($stats['items'], 3)] : null,
        ])->response();
    }

    public function receiptSlip(Request $request, Slips $slips, Sale $sale): JsonResponse
    {
        $this->authorizeView($request, $sale);
        $user = $request->user();

        return response()->json($slips->receipt($user, $sale) + [
            // Money only goes back on the owner's say; a sale with returns is finished under Returns.
            'can_refund' => $user->hasPermission('sales.refund') && $sale->status === 'completed' && $sale->source !== 'import'
                && $sale->returns->where('status', '!=', 'swapped')->isEmpty() && ($sale->moneyReceived() === 0 || $user->isOwner()),
            'refund_methods' => $sale->moneyReceived() > 0 ? $this->checkout->tenders($user->business_id) : [],
        ]);
    }

    public function refundSale(Request $request, Sale $sale, Refunds $refunds): JsonResponse
    {
        $this->authorizeView($request, $sale);
        $data = $request->validate([
            'method' => ['nullable', 'string', 'max:60'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $refunds->process($request->user(), $sale, $data['method'] ?? null, $data['reason']);

        return response()->json(['ok' => true]);
    }
}
