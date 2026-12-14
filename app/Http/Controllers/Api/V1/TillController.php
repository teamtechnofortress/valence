<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\PosController;
use App\Http\Controllers\SavedSaleController;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\SavedSale;
use App\Services\Slips;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;

/**
 * The app's till. Completing, saving and adding a salesman go to the website's own controllers;
 * this adds only what a phone cannot take from the web page.
 */
class TillController extends PosController
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(Arr::except($this->tillData($request->user()), ['urls', 'load', 'layout']));
    }

    /** The server does the sums, so the phone never has its own version of them. */
    public function quote(Request $request): JsonResponse
    {
        $input = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.type' => ['required', 'in:product,service'],
            'items.*.id' => ['required', 'integer'],
            'items.*.variant_id' => ['nullable', 'integer'],
            'items.*.bulk_id' => ['nullable', 'integer'],
            'items.*.qty' => ['required'],
            'items.*.price' => ['nullable'],
            'customer_id' => ['nullable', 'integer'],
            'discount_type' => ['nullable', 'in:amount,percent'],
            'discount_value' => ['nullable'],
            'use_store_credit' => ['nullable', 'boolean'],
            'saved_id' => ['nullable', 'integer'],
        ], ['items.required' => 'The cart is empty.']);

        $user = $request->user();
        // Someone who may not create sales can only price a saved cart, as it was saved.
        if (! $user->hasPermission('sales.create')) {
            $saved = SavedSale::visibleTo($user)->findOrFail($input['saved_id'] ?? 0);
            $input = ['customer_id' => $saved->customer_id] + $saved->cart + $input;
        }

        $customer = empty($input['customer_id']) ? null : Customer::find($input['customer_id']);
        $quote = $this->checkout->quote($user, $input['items'], $input['discount_value'] ?? null, $customer?->id, $input['discount_type'] ?? 'percent');
        $credit = ! empty($input['use_store_credit']) && $customer ? min($customer->store_credit, $quote['total']) : 0;

        return response()->json([
            'lines' => array_map(fn (array $line) => Arr::only($line, ['name', 'quantity', 'unit_price', 'line_total', 'bulk_unit', 'units_per_bulk']), $quote['lines']),
            'subtotal' => $quote['subtotal'],
            'discount' => $quote['discount'],
            'tax' => $quote['tax'],
            'tax_name' => $quote['tax_name'],
            'total' => $quote['total'],
            'store_credit_used' => $credit,
            'due' => $quote['total'] - $credit,
        ]);
    }

    public function savedSale(Request $request, int $saved): JsonResponse
    {
        return response()->json(SavedSale::visibleTo($request->user())->with(['user', 'customer'])->findOrFail($saved)->forTill());
    }

    public function docketSlip(Request $request, Slips $slips, int $saved): JsonResponse
    {
        abort_unless($this->settings->get($request->user()->business_id, 'dockets_enabled'), 404);

        return response()->json($slips->docket($request->user(), SavedSale::visibleTo($request->user())->with(['user', 'customer'])->findOrFail($saved)));
    }

    /** The very PDF the website shares on WhatsApp. */
    public function receiptPdf(Request $request, Sale $sale): Response
    {
        return $this->receipt($request->merge(['pdf' => true]), $sale);
    }

    public function docketPdf(Request $request, SavedSaleController $savedSales, int $saved): Response
    {
        return $savedSales->docket($request->merge(['pdf' => true]), $this->checkout, $this->settings, $saved);
    }
}
