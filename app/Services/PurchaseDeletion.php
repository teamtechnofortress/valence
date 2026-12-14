<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\RegisterEntry;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Removes a purchase for good, for the Owner only, e.g. one entered while trying the system out.
 * The drinks it added leave the stock again, and its payments, batches and supplier's invoice files go with it.
 * Cost and selling prices it changed are left as they are (they can be edited on the product).
 */
class PurchaseDeletion
{
    public function delete(User $user, Purchase $purchase): void
    {
        abort_unless($user->isOwner(), 403, 'Only the Owner can delete a purchase.');

        $folder = null;
        DB::transaction(function () use ($user, $purchase, &$folder) {
            $purchase = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail()->load(['items', 'returns', 'supplier']);

            if ($purchase->returns->isNotEmpty()) {
                $this->fail('Goods from this purchase were sent back to the supplier, so it cannot be deleted.');
            }
            if ($purchase->purchase_order_id) {
                $this->fail('This purchase was made by receiving a Purchase Order, so it cannot be deleted here.');
            }

            // Take the received drinks out of stock, but never below nothing: if some were already sold, say so.
            $units = [];
            foreach ($purchase->items as $item) {
                $key = $item->product_variant_id ? 'v'.$item->product_variant_id : 'p'.$item->product_id;
                $units[$key] = ['item' => $item, 'units' => ($units[$key]['units'] ?? 0) + (float) $item->base_units];
            }
            foreach ($units as $row) {
                $have = $row['item']->product_variant_id
                    ? (float) ProductVariant::whereKey($row['item']->product_variant_id)->value('stock')
                    : (float) Product::withTrashed()->whereKey($row['item']->product_id)->value('stock');
                if ($row['units'] > $have + 0.0005) {
                    $this->fail("There is not enough {$row['item']->name} in stock to take this purchase back out (".round($row['units'], 3)
                        .' came in, '.round($have, 3).' are left). Some were already sold, so use a Stock Adjustment instead.');
                }
            }
            foreach ($units as $row) {
                app(Purchases::class)->moveStock($row['item'], -$row['units']);
            }

            // Cash paid to the supplier out of the till.
            RegisterEntry::where('note', 'like', '%('.$purchase->number.')')->delete();

            $folder = "purchase-invoices/{$purchase->business_id}/{$purchase->id}";
            $purchase->delete(); // items, payments and batches go with it

            ActivityLogger::log('delete', 'Purchases', "Deleted {$purchase->number} from {$purchase->supplier->name}: "
                .Money::format($purchase->total), $user);
        });

        if ($folder) {
            Storage::disk('local')->deleteDirectory($folder);
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['purchase' => $message]);
    }
}
