<?php

namespace App\Services;

use App\Models\DamagedStock;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Money;
use App\Support\Quantity;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Damaged stock (spec Section 9), kept with what it cost. It leaves sellable stock when the owner
 * or manager approves it; what they record themselves counts at once.
 */
class Damages
{
    public function __construct(private Settings $settings, private Purchases $purchases) {}

    /** @param  array{token: string, what: string, qty: ?string, reason: string, note: ?string, damaged_on: string}  $data */
    public function record(User $user, array $data): DamagedStock
    {
        abort_unless($user->hasPermission('products.edit'), 403, 'Your role may not record damaged stock.');

        if ($existing = DamagedStock::where('client_token', $data['token'])->first()) {
            return $existing;
        }
        if ($data['damaged_on'] > $this->purchases->today($user->business_id)) {
            $this->fail('damaged_on', 'The date cannot be in the future.');
        }

        [$productId, $variantId, $bulkId] = array_pad(explode(':', $data['what']), 3, '');
        $product = Product::with(['variants', 'bulkPrices'])->find($productId) ?? $this->fail('what', 'That product was not found.');
        $variant = $product->has_variants
            ? ($product->variants->firstWhere('id', (int) $variantId) ?? $this->fail('what', "Choose which {$product->name}."))
            : null;
        $tier = $bulkId ? ($product->bulkPrices->firstWhere('id', (int) $bulkId) ?? $this->fail('what', 'That pack size no longer exists.')) : null;
        $name = $product->name.($variant ? ' ('.$variant->label().')' : '');

        $quantity = Quantity::normalize($data['qty']);
        if ($quantity === null || ! preg_match('/^\d{1,7}(\.\d{1,3})?$/', $quantity) || (float) $quantity <= 0) {
            $this->fail('qty', 'Enter how many are damaged.');
        }
        $milli = (int) round((float) $quantity * 1000);
        if ($milli % 1000 !== 0 && ! $this->settings->get($user->business_id, 'decimal_quantity')) {
            $this->fail('qty', 'Decimal quantities are switched off in Settings.');
        }
        $per = $tier?->units_per_bulk ?? 1;
        $units = $milli * $per / 1000;

        try {
            return DB::transaction(function () use ($user, $data, $product, $variant, $tier, $name, $quantity, $per, $units) {
                $approver = $user->hasPermission('stock_adjustments.approve');
                $this->checkStock($user, (float) ($variant?->stock ?? $product->stock), $units, $product->unit, $name);

                $record = DamagedStock::create([
                    'store_id' => $user->store()?->id,
                    'user_id' => $user->id,
                    'product_id' => $product->id,
                    'product_variant_id' => $variant?->id,
                    'client_token' => $data['token'],
                    'name' => $name,
                    'unit' => $tier?->bulk_unit ?? $product->unit,
                    'units_per_bulk' => $per,
                    'quantity' => $quantity,
                    'base_units' => number_format($units, 3, '.', ''),
                    'value' => (int) round($units * ($variant?->cost ?? $product->cost)),
                    'reason' => $data['reason'],
                    'note' => $data['note'],
                    'damaged_on' => $data['damaged_on'],
                    'status' => $approver ? 'approved' : 'pending',
                    'decided_by' => $approver ? $user->id : null,
                    'decided_at' => $approver ? now() : null,
                ]);
                if ($approver) {
                    $this->remove($user, $record);
                }
                ActivityLogger::log('damage', 'Damaged Stock', "{$record->number()}: ".(float) $quantity." × {$record->unitLabel()} {$name}, "
                    .$record->reasonLabel().', value '.Money::format($record->value).($approver ? '' : ' — waiting for approval'), $user);

                return $record;
            });
        } catch (UniqueConstraintViolationException $e) {
            return DamagedStock::where('client_token', $data['token'])->first() ?? throw $e;
        }
    }

    /** @param  'approved'|'rejected'  $status */
    public function decide(User $user, DamagedStock $record, string $status): void
    {
        abort_unless($user->hasPermission('stock_adjustments.approve'), 403, 'Your role may not approve damaged stock.');

        DB::transaction(function () use ($user, $record, $status) {
            $record = DamagedStock::whereKey($record->id)->lockForUpdate()->firstOrFail();
            if ($record->status === $status) {
                return;
            }
            if ($record->status !== 'pending') {
                $this->fail('record', "{$record->number()} is not waiting for approval.");
            }
            if ($status === 'approved') {
                $this->remove($user, $record);
            }
            $record->update(['status' => $status, 'decided_by' => $user->id, 'decided_at' => now()]);
            ActivityLogger::log($status === 'approved' ? 'approve' : 'reject', 'Damaged Stock',
                "{$record->number()} {$status}: ".(float) $record->quantity." × {$record->unitLabel()} {$record->name}, value ".Money::format($record->value), $user);
        });
    }

    /** Takes the drinks of an approved record out of sellable stock. */
    private function remove(User $user, DamagedStock $record): void
    {
        $units = (float) $record->base_units;
        $change = ['stock' => DB::raw('ROUND(stock - '.sprintf('%.3F', $units).', 3)')];
        Product::withTrashed()->whereKey($record->product_id)->update($change);
        if ($record->product_variant_id) {
            ProductVariant::whereKey($record->product_variant_id)->update($change);
        }
        $product = Product::withTrashed()->findOrFail($record->product_id);
        $left = (float) ($record->product_variant_id ? ProductVariant::whereKey($record->product_variant_id)->value('stock') : $product->stock);
        $this->checkStock($user, $left + $units, $units, $product->unit, $record->name);
    }

    private function checkStock(User $user, float $stock, float $units, string $unit, string $name): void
    {
        if (round($stock - $units, 3) < 0 && ! $this->settings->get($user->business_id, 'negative_stock')) {
            $this->fail('qty', 'Only '.rtrim(rtrim(number_format($stock, 3, '.', ''), '0'), '.')." {$unit} of {$name} are in stock.");
        }
    }

    /**
     * Damaged drinks going back to the supplier. They left stock when they were recorded,
     * so nothing moves here: this only says where they went and when.
     *
     * @param  int[]  $ids
     */
    public function sendBack(User $user, array $ids, Supplier $supplier, string $date): int
    {
        if ($date > $this->purchases->today($user->business_id)) {
            $this->fail('sent_back_on', 'The date cannot be in the future.');
        }

        return DB::transaction(function () use ($user, $ids, $supplier, $date) {
            $records = DamagedStock::approved()->whereKey($ids)->whereNull('sent_back_on')->lockForUpdate()->get();
            if ($records->isEmpty()) {
                $this->fail('records', 'Tick at least one record that is still in the store.');
            }
            if ($early = $records->first(fn (DamagedStock $r) => $r->damaged_on->toDateString() > $date)) {
                $this->fail('sent_back_on', "{$early->number()} was damaged after that date.");
            }
            DamagedStock::whereKey($records->modelKeys())->update(['supplier_id' => $supplier->id, 'sent_back_on' => $date]);
            ActivityLogger::log('return', 'Damaged Stock', 'Sent back to '.$supplier->name.', value '.Money::format((int) $records->sum('value'))
                .': '.$records->map->number()->implode(', '), $user);

            return $records->count();
        });
    }

    /** For a record ticked by mistake. */
    public function keepBack(User $user, DamagedStock $record): void
    {
        if (! $record->sent_back_on) {
            return;
        }
        $record->update(['supplier_id' => null, 'sent_back_on' => null]);
        ActivityLogger::log('update', 'Damaged Stock', "{$record->number()} marked as still in the store, not sent back", $user);
    }

    /** A customer's damaged drinks, already replaced. Returns has moved the stock; this keeps the record. */
    public function fromSwap(User $user, SaleReturn $return, SaleItem $item, float $units): void
    {
        $product = Product::withTrashed()->find($item->product_id);
        $variant = $item->product_variant_id ? ProductVariant::find($item->product_variant_id) : null;

        DamagedStock::create([
            'store_id' => $user->store()?->id,
            'user_id' => $user->id,
            'product_id' => $item->product_id,
            'product_variant_id' => $item->product_variant_id,
            'sale_return_id' => $return->id,
            'name' => $item->name,
            'unit' => $product->unit,
            'quantity' => number_format($units, 3, '.', ''),
            'base_units' => number_format($units, 3, '.', ''),
            'value' => (int) round($units * ($variant?->cost ?? $product->cost)),
            'reason' => DamagedStock::SWAP,
            'damaged_on' => $this->purchases->today($user->business_id),
        ]);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
