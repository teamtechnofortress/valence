<?php

namespace App\Services;

use App\Models\Purchase;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Money;
use App\Support\Quantity;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Purchase orders (spec Section 10). An order plans goods and moves nothing. Each delivery received
 * makes a purchase from what actually arrived, which adds the stock; the order stays open until
 * everything ordered has come, or someone closes it.
 */
class PurchaseOrders
{
    private const ITEM_FIELDS = ['product_id', 'product_variant_id', 'name', 'unit', 'units_per_bulk', 'quantity', 'unit_cost', 'line_total'];

    public function __construct(private Purchases $purchases) {}

    /**
     * @param  array{token: string, order_to: string, supplier_id: ?int, expected_date: ?string, notes: ?string, tax_rate: ?string, items: array}  $data
     */
    public function create(User $user, array $data): PurchaseOrder
    {
        abort_unless($user->hasPermission('purchase_orders.create'), 403, 'Your role may not create purchase orders.');

        if ($existing = PurchaseOrder::where('client_token', $data['token'])->first()) {
            return $existing;
        }
        $supplier = null;
        if ($data['order_to'] !== 'warehouse') {
            $supplier = Supplier::find($data['supplier_id']) ?? $this->fail('supplier_id', 'Choose who the order is going to.');
        }
        $today = $this->purchases->today($user->business_id);
        if ($data['expected_date'] && $data['expected_date'] < $today) {
            $this->fail('expected_date', 'The expected delivery date cannot be in the past.');
        }
        $lines = array_map(fn ($item) => $this->purchases->line($user, $item), array_values($data['items']));
        $sum = $this->purchases->totals($lines, $data['tax_rate']);

        try {
            return DB::transaction(function () use ($user, $data, $supplier, $today, $lines, $sum) {
                $order = PurchaseOrder::create([
                    'store_id' => $user->store()?->id,
                    'user_id' => $user->id,
                    'client_token' => $data['token'],
                    'order_to' => $data['order_to'],
                    'supplier_id' => $supplier?->id,
                    'order_date' => $today,
                    'expected_date' => $data['expected_date'],
                    'notes' => $data['notes'],
                ] + $sum);
                $order->update(['number' => 'ORD-'.str_replace('-', '', $today).'-'.str_pad((string) $order->id, 5, '0', STR_PAD_LEFT)]);
                foreach ($lines as $line) {
                    $order->items()->create(array_intersect_key($line, array_flip(self::ITEM_FIELDS)));
                }
                ActivityLogger::log('create', 'Purchase Orders', "Created {$order->number} to {$order->toName()}: ".Money::format($order->total), $user);

                return $order;
            });
        } catch (UniqueConstraintViolationException $e) {
            return PurchaseOrder::where('client_token', $data['token'])->first() ?? throw $e;
        }
    }

    /**
     * Change an open order. What has already arrived stays: that line cannot go, or drop below it.
     *
     * @param  array{supplier_id: ?int, expected_date: ?string, notes: ?string, tax_rate: ?string, items: array}  $data
     */
    public function update(User $user, PurchaseOrder $order, array $data): void
    {
        abort_unless($user->hasPermission('purchase_orders.edit'), 403, 'Your role may not change purchase orders.');

        DB::transaction(function () use ($user, $order, $data) {
            $order = PurchaseOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! $order->canBeReceived()) {
                $this->fail('items', "{$order->number} is ".PurchaseOrder::STATUSES[$order->status].' and can no longer be edited.');
            }
            $supplier = Supplier::find($data['supplier_id']) ?? $this->fail('supplier_id', 'Choose who the order is going to.');
            if ($order->purchases()->exists() && $supplier->id !== $order->supplier_id) {
                $this->fail('supplier_id', 'Part of this order has arrived, so the supplier cannot change.');
            }
            if ($data['expected_date'] && $data['expected_date'] !== $order->expected_date?->toDateString()
                && $data['expected_date'] < $this->purchases->today($user->business_id)) {
                $this->fail('expected_date', 'The expected delivery date cannot be in the past.');
            }
            $lines = array_map(fn ($item) => $this->purchases->line($user, $item), array_values($data['items']));
            $sum = $this->purchases->totals($lines, $data['tax_rate']);

            $key = fn ($row) => implode(':', [$row['product_id'], $row['product_variant_id'], $row['unit'], (int) $row['units_per_bulk']]);
            $old = $order->items()->orderBy('id')->get()->all();
            foreach ($lines as $line) {
                $fields = array_intersect_key($line, array_flip(self::ITEM_FIELDS));
                $at = array_key_first(array_filter($old, fn ($item) => $key($item) === $key($line)));
                if ($at === null) {
                    $order->items()->create($fields);

                    continue;
                }
                $item = $old[$at];
                unset($old[$at]);
                if ((float) $fields['quantity'] < (float) $item->received_quantity) {
                    $this->fail('items', (float) $item->received_quantity." of {$item->name} has already arrived, so the order cannot be for less.");
                }
                $item->update($fields);
            }
            foreach ($old as $item) {
                if ((float) $item->received_quantity > 0) {
                    $this->fail('items', "{$item->name} has already partly arrived, so it cannot be removed.");
                }
                $item->delete();
            }

            $order->update(['supplier_id' => $supplier->id, 'expected_date' => $data['expected_date'], 'notes' => $data['notes']] + $sum);
            if ($order->status === 'partial' && $order->items()->get()->every(fn ($item) => $item->remaining() <= 0)) {
                $order->update(['status' => 'received']);
            }
            ActivityLogger::log('update', 'Purchase Orders', "Edited {$order->number}: now ".Money::format($sum['total']), $user);
        });
    }

    public function move(User $user, PurchaseOrder $order, string $status): void
    {
        abort_unless($user->hasPermission('purchase_orders.edit'), 403, 'Your role may not change purchase orders.');

        DB::transaction(function () use ($user, $order, $status) {
            $order = PurchaseOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->status === $status) {
                return;
            }
            if (! in_array($status, $order->moves(), true)) {
                $this->fail('status', "{$order->number} is ".PurchaseOrder::STATUSES[$order->status].' and cannot be marked '.PurchaseOrder::STATUSES[$status].'.');
            }
            $from = $order->status;
            $order->update(['status' => $status]);
            ActivityLogger::log('update', 'Purchase Orders', "{$order->number}: ".PurchaseOrder::STATUSES[$from].' → '.PurchaseOrder::STATUSES[$status], $user);
        });
    }

    /**
     * What arrived this time. Quantity 0 leaves a line for later.
     *
     * @param  array{token: string, qty: array, cost: array, batch_no: array, expiry_date: array, invoice_no: ?string, purchase_date: string,
     *     due_date: ?string, notes: ?string, auth_code: ?string}  $data
     */
    public function receive(User $user, PurchaseOrder $order, array $data): Purchase
    {
        abort_unless($user->hasPermission('purchase_orders.receive'), 403, 'Your role may not receive purchase orders.');

        // The same receipt submitted twice is the same purchase.
        $token = 'po-'.$data['token'];
        if ($existing = $order->purchases()->where('client_token', $token)->first()) {
            return $existing;
        }
        $this->checkReceivable($order);
        if ($data['purchase_date'] < $order->order_date->toDateString()) {
            $this->fail('purchase_date', 'The received date cannot be before the order was made.');
        }
        $this->purchases->checkPaperwork($user, $order->supplier_id, $data['purchase_date'], $data['due_date'], $data['invoice_no']);

        $lines = $arrived = [];
        foreach ($order->items()->orderBy('id')->get() as $item) {
            $qty = Quantity::normalize($data['qty'][$item->id] ?? null);
            if ($qty === null) {
                $this->fail('items', "Enter how many {$item->name} arrived, or 0 if none did.");
            }
            $arrived[$item->id] = $qty;
            if ((float) $qty === 0.0) {
                continue;
            }
            $lines[] = $this->purchases->arrived($user, $item, [
                'qty' => $qty,
                'cost' => (string) ($data['cost'][$item->id] ?? ''),
                'batch_no' => $data['batch_no'][$item->id] ?? null,
                'expiry_date' => $data['expiry_date'][$item->id] ?? null,
            ]);
        }
        if (! $lines) {
            $this->fail('items', 'Nothing was entered as arrived.');
        }
        $this->purchases->checkExpiry($user, $lines);
        $this->purchases->checkCode($user, $data['auth_code']);

        try {
            return DB::transaction(function () use ($user, $order, $data, $lines, $arrived, $token) {
                $order = PurchaseOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
                $this->checkReceivable($order);

                $purchase = $this->purchases->fromOrder($user, $order, $lines,
                    array_intersect_key($data, array_flip(['invoice_no', 'purchase_date', 'due_date', 'notes'])), $token);
                $items = $order->items()->get();
                foreach ($items as $item) {
                    $item->update(['received_quantity' => round((float) $item->received_quantity + (float) ($arrived[$item->id] ?? 0), 3)]);
                }
                $done = $items->every(fn ($item) => $item->remaining() <= 0);
                $order->update(['status' => $done ? 'received' : 'partial']);
                ActivityLogger::log('receive', 'Purchase Orders', ($done ? 'Received' : 'Part received')." {$order->number} as {$purchase->number}", $user);

                return $purchase;
            });
        } catch (UniqueConstraintViolationException $e) {
            return $order->purchases()->where('client_token', $token)->first() ?? throw $e;
        }
    }

    private function checkReceivable(PurchaseOrder $order): void
    {
        if (! $order->canBeReceived()) {
            $this->fail('items', $order->order_to === 'warehouse'
                ? 'A warehouse order is completed through Incoming Supply.'
                : "{$order->number} is ".PurchaseOrder::STATUSES[$order->status].' and cannot be received.');
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
