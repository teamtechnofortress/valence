<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\SavedSale;
use App\Services\ActivityLogger;
use App\Services\Checkout;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Save and Load at the till: the store keeper saves a cart, the accountant loads and completes it. */
class SavedSaleController extends Controller
{
    private const CUSTOMER = ['id', 'name', 'phone', 'status', 'type', 'price_group', 'store_credit'];

    public function index(Request $request)
    {
        return response()->json(SavedSale::visibleTo($request->user())->with(['user', 'customer'])->orderBy('id')->get()
            ->map(fn (SavedSale $saved) => [
                'id' => $saved->id,
                'total' => $saved->total,
                'by' => $saved->user->name,
                'at' => fmt_datetime($saved->updated_at),
                'customer' => $saved->customer?->only(self::CUSTOMER),
                'cart' => $saved->cart,
            ]));
    }

    public function store(Request $request, Checkout $checkout)
    {
        $input = $request->validate([
            'saved_id' => ['nullable', 'integer'],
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
            'note' => ['nullable', 'string', 'max:1000'],
        ], ['items.required' => 'The cart is empty.']);

        $user = $request->user();
        $customer = empty($input['customer_id']) ? null : Customer::find($input['customer_id']);
        if (! empty($input['customer_id']) && ! $customer) {
            throw ValidationException::withMessages(['customer_id' => 'That salesman was not found.']);
        }

        // The same price and discount rules as a sale; everything is checked again on completion.
        $quote = $checkout->quote($user, $input['items'], $input['discount_value'] ?? null, $customer?->id, $input['discount_type'] ?? 'percent');

        $saved = empty($input['saved_id']) ? new SavedSale(['user_id' => $user->id])
            : SavedSale::visibleTo($user)->find($input['saved_id']);
        if (! $saved) {
            throw ValidationException::withMessages(['saved_id' => 'That saved sale was already completed or deleted.']);
        }

        $saved->fill([
            'customer_id' => $customer?->id,
            'total' => $quote['total'],
            'cart' => array_intersect_key($input, array_flip(['items', 'discount_type', 'discount_value', 'note'])),
        ])->save();

        ActivityLogger::log('save', 'Sales', 'Saved a sale of '.Money::format($saved->total).' for '.($customer?->name ?? 'a walk-in customer'), $user);

        return response()->json(['id' => $saved->id, 'waiting' => SavedSale::visibleTo($user)->count()], 201);
    }

    public function destroy(Request $request, int $saved)
    {
        $saved = SavedSale::visibleTo($request->user())->findOrFail($saved);
        $saved->delete();
        ActivityLogger::log('delete', 'Sales', 'Deleted a saved sale of '.Money::format($saved->total), $request->user());

        return response()->json(['waiting' => SavedSale::visibleTo($request->user())->count()]);
    }
}
