<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\PurchaseController as WebPurchaseController;
use App\Models\Supplier;
use App\Services\AuthorizationCodes;
use App\Services\Checkout;
use App\Services\Purchases;
use App\Services\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Recording a purchase on the phone, with the website's rules. */
class PurchaseController extends WebPurchaseController
{
    /** What the new purchase form needs. */
    public function options(Request $request, Purchases $purchases, Checkout $checkout, Settings $settings, AuthorizationCodes $codes): JsonResponse
    {
        $business = $request->user()->business_id;

        return response()->json([
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            'items' => collect($purchases->choices($business))->map(fn (array $choice, string $what) => [
                'what' => $what, 'label' => $choice['label'], 'cost' => money($choice['cost']), 'cost_kobo' => (int) $choice['cost'],
            ])->values(),
            'today' => $purchases->today($business),
            'methods' => $checkout->payOutMethods($business),
            'has_till' => (bool) $settings->get($business, 'cash_register'),
            'track_batches' => (bool) $settings->get($business, 'track_batches'),
            'track_expiry' => (bool) $settings->get($business, 'track_expiry'),
            'needs_code' => $codes->required($request->user(), 'purchase'),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function add(Request $request): JsonResponse
    {
        $purchase = $this->recordFrom($request);

        return response()->json(['id' => $purchase->id, 'number' => $purchase->number], 201);
    }

    public function code(Request $request, AuthorizationCodes $codes): JsonResponse
    {
        $codes->issue($request->user(), 'purchase');

        return response()->json(['message' => 'Code emailed. It works for 15 minutes.']);
    }
}
