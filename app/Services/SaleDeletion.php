<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Removes a sale for good, for the Owner only, e.g. a sale made while trying the system out.
 * Stock a completed sale took out goes back, and its money, debt and crate records go with it.
 */
class SaleDeletion
{
    public function delete(User $user, Sale $sale): void
    {
        abort_unless($user->isOwner(), 403, 'Only the Owner can delete a sale.');

        DB::transaction(function () use ($user, $sale) {
            $sale = Sale::whereKey($sale->id)->lockForUpdate()->firstOrFail()->load(['items', 'payments', 'credit.payments', 'returns', 'invoice']);

            if ($sale->returns->isNotEmpty()) {
                $this->fail('Part of this sale was returned, so it cannot be deleted.');
            }
            if ($sale->invoice) {
                $this->fail('This sale belongs to an invoice, so it cannot be deleted.');
            }
            if ($sale->credit?->payments->isNotEmpty()) {
                $this->fail('Money has been paid against this sale\'s debt, so it cannot be deleted.');
            }

            // A refunded sale already put its stock and store credit back.
            if ($sale->status === 'completed' && $sale->source !== 'import') {
                $credit = (int) $sale->payments->where('method', Checkout::STORE_CREDIT)->sum('amount');
                if ($credit > 0) {
                    Customer::withTrashed()->whereKey($sale->customer_id)->increment('store_credit', $credit);
                }
                foreach ($sale->items as $item) {
                    $units = (float) $item->base_units;
                    if (! $item->product_id || $units <= 0) {
                        continue;
                    }
                    $back = ['stock' => DB::raw('ROUND(stock + '.sprintf('%.3F', $units).', 3)')];
                    Product::withTrashed()->whereKey($item->product_id)->update($back);
                    if ($item->product_variant_id) {
                        ProductVariant::whereKey($item->product_variant_id)->update($back);
                    }
                }
            }

            $sale->delete(); // items, payments, debt, refund, delivery, register and crate entries go with it

            ActivityLogger::log('delete', 'Sales', "Deleted {$sale->number} ({$sale->status})", $user);
        });
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['sale' => $message]);
    }
}
