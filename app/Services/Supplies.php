<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Supply;
use App\Models\SupplyItem;
use App\Models\User;
use App\Support\Money;
use App\Support\Quantity;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Incoming Supply (spec Section 10): the warehouse fulfils a "My Warehouse" purchase order and
 * the store accepts it.
 *
 * THE STOCK RULE: stock moves on Accept, and only then. Sending adds nothing and rejecting adds
 * nothing. The warehouse's own stock is not kept in this app, so there is nothing to take off there.
 * An internal supply is not a purchase: nothing is owed and no money moves.
 */
class Supplies
{
    public const FROM = 'My Warehouse';

    public function __construct(private Purchases $purchases, private Settings $settings) {}

    /** @param  array{token: string, sent_date: string, note: ?string, qty: array, batch_no: array, expiry_date: array}  $data */
    public function send(User $user, PurchaseOrder $order, array $data): Supply
    {
        abort_unless($user->hasPermission('purchase_orders.edit'), 403, 'Your role may not send supplies.');

        if ($existing = Supply::where('client_token', $data['token'])->first()) {
            return $existing;
        }
        $this->checkSuppliable($order);
        if ($data['sent_date'] > $this->purchases->today($user->business_id)) {
            $this->fail('sent_date', 'The sent date cannot be in the future.');
        }
        if ($data['sent_date'] < $order->order_date->toDateString()) {
            $this->fail('sent_date', 'The sent date cannot be before the order was made.');
        }

        $lines = [];
        foreach ($order->items()->orderBy('id')->get() as $item) {
            $qty = Quantity::normalize($data['qty'][$item->id] ?? null);
            if ($qty === null) {
                $this->fail('items', "Enter how many {$item->name} are being sent, or 0 if none are.");
            }
            if ((float) $qty === 0.0) {
                continue;
            }
            $line = $this->purchases->arrived($user, $item, [
                'qty' => $qty,
                'cost' => Money::toInput($item->unit_cost),
                'batch_no' => $data['batch_no'][$item->id] ?? null,
                'expiry_date' => $data['expiry_date'][$item->id] ?? null,
            ]);
            unset($line['selling_price']);
            $lines[] = $line + ['purchase_order_item_id' => $item->id];
        }
        if (! $lines) {
            $this->fail('items', 'Nothing was entered as sent. If nothing is coming, mark the order Cancelled or Declined instead.');
        }

        try {
            return DB::transaction(function () use ($user, $order, $data, $lines) {
                $order = PurchaseOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
                $this->checkSuppliable($order);

                $note = "Fulfills purchase order {$order->number}";
                $supply = Supply::create([
                    'store_id' => $order->store_id,
                    'purchase_order_id' => $order->id,
                    'user_id' => $user->id,
                    'client_token' => $data['token'],
                    'from_name' => self::FROM,
                    'sent_date' => $data['sent_date'],
                    'note' => $data['note'] ? "{$note}\n{$data['note']}" : $note,
                    'total' => array_sum(array_column($lines, 'line_total')),
                ]);
                $supply->update(['number' => 'SUP-'.str_pad((string) $supply->id, 8, '0', STR_PAD_LEFT)]);
                foreach ($lines as $line) {
                    $supply->items()->create($line);
                }
                $order->update(['status' => 'fulfilled']);
                ActivityLogger::log('create', 'Incoming Supply', "{$supply->number} sent from ".self::FROM." for {$order->number}: "
                    .$this->listing($supply).'. No stock added yet.', $user);

                return $supply;
            });
        } catch (UniqueConstraintViolationException $e) {
            return Supply::where('client_token', $data['token'])->first() ?? throw $e;
        }
    }

    /** The store has the goods: this is the one moment stock is added. Pressing it again does nothing. */
    public function accept(User $user, Supply $supply): void
    {
        abort_unless($user->hasPermission('purchase_orders.receive'), 403, 'Your role may not accept supplies.');

        DB::transaction(function () use ($user, $supply) {
            [$order, $supply] = $this->lock($supply);
            if ($supply->status === 'accepted') {
                return;
            }
            $this->checkWaiting($supply);

            foreach ($supply->items()->orderBy('id')->get() as $item) {
                $this->shelve($user, $supply, $item);
            }
            $sent = $supply->items()->pluck('quantity', 'purchase_order_item_id');
            foreach ($order->items()->get() as $ordered) {
                $ordered->update(['received_quantity' => $sent[$ordered->id] ?? 0]);
            }
            $supply->update(['status' => 'accepted', 'decided_by' => $user->id, 'decided_at' => now()]);
            $order->update(['status' => 'received']);
            ActivityLogger::log('receive', 'Incoming Supply', "Accepted {$supply->number} for {$order->number}. Stock added: ".$this->listing($supply), $user);
        });
    }

    /** Wrong or never arrived. Nothing is added and the order can be fulfilled again. */
    public function reject(User $user, Supply $supply, string $reason): void
    {
        abort_unless($user->hasPermission('purchase_orders.receive'), 403, 'Your role may not reject supplies.');

        DB::transaction(function () use ($user, $supply, $reason) {
            [$order, $supply] = $this->lock($supply);
            if ($supply->status === 'rejected') {
                return;
            }
            $this->checkWaiting($supply);

            $supply->update(['status' => 'rejected', 'decided_by' => $user->id, 'decided_at' => now(), 'reject_reason' => $reason]);
            $order->update(['status' => 'sent']);
            ActivityLogger::log('reject', 'Incoming Supply', "Rejected {$supply->number} for {$order->number}. No stock added. Reason: {$reason}", $user);
        });
    }

    /** Order first, then supply: the same order of locks everywhere. @return array{0: PurchaseOrder, 1: Supply} */
    private function lock(Supply $supply): array
    {
        $order = PurchaseOrder::whereKey($supply->purchase_order_id)->lockForUpdate()->firstOrFail();

        return [$order, Supply::whereKey($supply->id)->lockForUpdate()->firstOrFail()];
    }

    private function shelve(User $user, Supply $supply, SupplyItem $item): void
    {
        $product = Product::withTrashed()->with('variants')->findOrFail($item->product_id);
        if ($product->has_variants && ! $product->variants->firstWhere('id', $item->product_variant_id)) {
            $this->fail('supply', "{$item->name} no longer exists. Reject this supply and send it again.");
        }
        $this->purchases->moveStock($item, (float) $item->base_units);

        $tracked = (bool) $this->settings->get($user->business_id, 'track_batches');
        if (! $tracked && ! $item->batch_no && ! $item->expiry_date) {
            return;
        }
        $batch = Batch::create([
            'product_id' => $item->product_id,
            'product_variant_id' => $item->product_variant_id,
            'supply_id' => $supply->id,
            'batch_no' => $item->batch_no,
            'quantity' => $item->base_units,
            'expiry_date' => $item->expiry_date,
        ]);
        if (! $batch->batch_no && $tracked) {
            $number = 'B-'.str_replace('-', '', substr($this->purchases->today($user->business_id), 2)).'-'.str_pad((string) $batch->id, 3, '0', STR_PAD_LEFT);
            $batch->update(['batch_no' => $number]);
            $item->update(['batch_no' => $number]);
        }
    }

    private function listing(Supply $supply): string
    {
        return Str::limit($supply->items()->orderBy('id')->get()
            ->map(fn ($i) => (float) $i->quantity." {$i->unit} {$i->name}")->implode(', '), 900);
    }

    private function checkSuppliable(PurchaseOrder $order): void
    {
        if (! $order->canBeSupplied()) {
            $this->fail('items', $order->order_to !== 'warehouse'
                ? 'Only a “My Warehouse” order is fulfilled by a supply.'
                : "{$order->number} is ".PurchaseOrder::STATUSES[$order->status].' and cannot be sent.');
        }
    }

    private function checkWaiting(Supply $supply): void
    {
        if ($supply->status !== 'sent') {
            $this->fail('supply', "{$supply->number} is already ".mb_strtolower(Supply::STATUSES[$supply->status]).'.');
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
