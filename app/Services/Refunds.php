<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Refund;
use App\Models\Register;
use App\Models\Sale;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Refunds a whole sale (spec Sections 8 and 21): stock goes back, the refund is recorded,
 * the register reflects the money handed out and any unpaid balance is cancelled.
 * Partial and damaged-goods returns belong to the Returns & Cancellations module.
 */
class Refunds
{
    public function __construct(private Settings $settings, private Checkout $checkout) {}

    public function process(User $user, Sale $sale, ?string $method, string $reason): Refund
    {
        abort_unless($user->hasPermission('sales.refund'), 403, 'Your role does not have permission to process refunds.');

        if ($sale->source === 'import') {
            $this->fail('sale', 'This sale was imported as a historical record. It never moved stock here, so it cannot be refunded.');
        }

        return DB::transaction(function () use ($user, $sale, $method, $reason) {
            // Claim the sale first: of two people refunding at once, only one gets past this line.
            if (! Sale::whereKey($sale->id)->where('status', 'completed')->update(['status' => 'refunded'])) {
                $this->fail('sale', 'This sale has already been refunded.');
            }
            $sale->refresh()->load(['items', 'credit']);

            $amount = $sale->moneyReceived();
            if ($amount === 0) {
                $method = null;
            } elseif (! in_array($method, $this->checkout->tenders($user->business_id), true)) {
                $this->fail('method', 'Choose how the money is being returned.');
            }

            foreach ($sale->items as $item) {
                $units = (float) $item->base_units;
                if (! $item->product_id || $units <= 0) {
                    continue; // services have no stock
                }
                $back = ['stock' => DB::raw('ROUND(stock + '.sprintf('%.3F', $units).', 3)')];
                Product::withTrashed()->whereKey($item->product_id)->update($back);
                if ($item->product_variant_id) {
                    ProductVariant::whereKey($item->product_variant_id)->update($back);
                }
            }

            $refund = $sale->refund()->create([
                'user_id' => $user->id,
                'amount' => $amount,
                'method' => $method,
                'reason' => $reason,
                'refunded_at' => now(),
            ]);

            if ($amount > 0 && $this->settings->get($user->business_id, 'cash_register')) {
                $sale->registerEntries()->create([
                    'register_id' => Register::openFor($user, $sale->store_id)->id,
                    'user_id' => $user->id,
                    'type' => 'refund',
                    'method' => $method,
                    'amount' => -$amount,
                ]);
            }

            $cancelled = $sale->credit?->outstanding() ?? 0;
            $sale->credit?->update(['status' => 'cancelled']);

            ActivityLogger::log('refund', 'Sales', "Refunded {$sale->number}: "
                .($amount > 0 ? Money::format($amount)." returned by {$method}" : 'no money returned')
                .($cancelled > 0 ? ', '.Money::format($cancelled).' owed cancelled' : '')
                .". Reason: {$reason}", $user);

            return $refund;
        });
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
