<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\PurchaseController as WebPurchaseController;
use App\Http\Controllers\PurchaseFileController;
use App\Models\Purchase;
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
            'require_expiry' => $purchases->requiresExpiry($business),
            'vat' => (string) config('wholesale.purchase_vat'),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function add(Request $request): JsonResponse
    {
        // The website's form always sends VAT; a phone that sends none is charged the same.
        $request->mergeIfMissing(['tax_rate' => (string) config('wholesale.purchase_vat')]);
        $purchase = $this->recordFrom($request);

        return response()->json(['id' => $purchase->id, 'number' => $purchase->number], 201);
    }

    /** The supplier's own invoice, photographed or chosen on the phone. */
    public function file(Request $request, Purchase $purchase): JsonResponse
    {
        $request->validate(['invoice_files' => ['required', 'array']] + PurchaseFileController::rules(),
            ['invoice_files.required' => 'Choose a photo or PDF first.'] + PurchaseFileController::messages());
        PurchaseFileController::attach($request, $purchase, $request->file('invoice_files'));

        return response()->json(['id' => $purchase->id], 201);
    }

    public function code(Request $request, AuthorizationCodes $codes): JsonResponse
    {
        $codes->issue($request->user(), 'purchase');

        return response()->json(['message' => 'Code emailed. It works for 15 minutes.']);
    }
}
