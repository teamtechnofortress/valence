<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchasePayment;
use App\Models\PurchaseReturn;
use App\Models\Register;
use App\Models\Supplier;
use App\Models\SupplyItem;
use App\Models\User;
use App\Support\Money;
use App\Support\Quantity;
use App\Support\TaxCalculator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Purchases (spec Section 10). Recording one puts stock on the shelf and creates what is owed;
 * sending goods back takes the stock off again and takes their value off what is owed.
 * What was paid becomes the product's cost, and the selling price follows it.
 * Cash comes out of the cash register only when the person recording it says it did.
 */
class Purchases
{
    public function __construct(private Settings $settings, private Checkout $checkout, private AuthorizationCodes $codes) {}

    public function today(int $businessId): string
    {
        return Carbon::now($this->settings->get($businessId, 'timezone'))->toDateString();
    }

    /**
     * @param  array{token: string, supplier_id: int, invoice_no: ?string, purchase_date: string, due_date: ?string, notes: ?string,
     *     tax_rate: ?string, items: array, payment: string (full, partial, none or paid), amount: ?string, method: ?string, reference: ?string, auth_code: ?string, from_till?: mixed}  $data
     */
    public function record(User $user, array $data): Purchase
    {
        abort_unless($user->hasPermission('purchases.create'), 403, 'Your role may not record purchases.');

        // The same form submitted twice is the same purchase.
        if ($existing = Purchase::where('client_token', $data['token'])->first()) {
            return $existing;
        }
        $supplier = Supplier::find($data['supplier_id']) ?? $this->fail('supplier_id', 'That supplier was not found.');
        if ($data['purchase_date'] > $this->today($user->business_id)) {
            $this->fail('purchase_date', 'The purchase date cannot be in the future.');
        }
        $this->checkDue($data['purchase_date'], $data['due_date']);
        $this->checkInvoiceNo($supplier->id, $data['invoice_no']);

        // Excise is only on a purchase recorded here: orders and warehouse supplies share line() but have no such column.
        $lines = array_map(fn ($item) => $this->arrival($user, $this->line($user, $item), $item) + ['excise_each' => $this->excise($item)], array_values($data['items']));
        $sum = $this->totals($lines, $data['tax_rate'] ?? null);

        // "paid": settled before the goods came (the client pays Coca-Cola first). No money is recorded here, only the status.
        $paid = match ($data['payment']) {
            'full', 'paid' => $sum['total'],
            'partial' => Money::fromInput($data['amount']) ?? $this->fail('amount', 'Enter the amount paid.'),
            default => 0,
        };
        if ($data['payment'] === 'partial' && ($paid <= 0 || $paid >= $sum['total'])) {
            $this->fail('amount', 'A part payment must be above zero and less than '.Money::format($sum['total']).'.');
        }
        $settled = $data['payment'] === 'paid';
        if ($paid > 0 && ! $settled) {
            $this->checkMethod($user, $data['method']);
        }
        $this->checkExpiry($user, $lines);
        $this->checkCode($user, $data['auth_code']);

        try {
            return DB::transaction(fn () => $this->post($user, $supplier, $data, $lines, $sum, $paid, $settled));
        } catch (UniqueConstraintViolationException $e) {
            return Purchase::where('client_token', $data['token'])->first() ?? throw $e;
        }
    }

    public function requiresExpiry(int $businessId): bool
    {
        return $this->settings->get($businessId, 'track_expiry') && $this->settings->get($businessId, 'require_expiry');
    }

    /** Called before anything is saved, so no one-time code is spent on a form that will be refused. */
    public function checkExpiry(User $user, array $lines): void
    {
        $missing = $this->requiresExpiry($user->business_id) ? array_filter($lines, fn ($line) => ! $line['expiry_date']) : [];
        if ($missing) {
            $this->fail('items', 'Enter the expiry date for '.implode(', ', array_unique(array_column($missing, 'name'))).'.');
        }
    }

    /**
     * The purchase made by receiving an order. Nothing is paid yet. The caller has checked
     * who may do this and holds the order locked inside a transaction.
     */
    public function fromOrder(User $user, PurchaseOrder $order, array $lines, array $details, string $token): Purchase
    {
        return $this->post($user, $order->supplier, $details + [
            'token' => $token, 'purchase_order_id' => $order->id, 'method' => null, 'reference' => null,
        ], $lines, $this->totals($lines, $order->tax_rate), 0);
    }

    /**
     * What was paid is what the drink costs now, and the selling price follows it (the client's rule:
     * selling price = cost price; it can still be edited afterwards). An old invoice entered late
     * does not undo the price of a newer one.
     */
    private function takeCost(User $user, Purchase $purchase, array $line): void
    {
        $cost = (int) round($line['unit_cost'] / $line['units_per_bulk']);
        if ($cost <= 0) {
            return; // free goods do not make the drink free to buy
        }
        $newer = PurchaseItem::where('product_id', $line['product_id'])->where('product_variant_id', $line['product_variant_id'])
            ->whereIn('purchase_id', Purchase::where('purchase_date', '>', $purchase->purchase_date->toDateString())->select('id'));
        if ($newer->exists()) {
            return;
        }
        $product = Product::findOrFail($line['product_id']);
        $row = $line['product_variant_id'] ? ProductVariant::findOrFail($line['product_variant_id']) : $product;
        $old = (int) ($row->cost ?? $product->cost);
        if ($old === $cost) {
            return;
        }
        $row->update(['cost' => $cost, 'selling_price' => $cost]);
        ActivityLogger::log('price change', 'Purchases', "{$purchase->number}: cost of {$line['name']} changed from "
            .Money::format($old).' to '.Money::format($cost)." per {$product->unit}", $user);
    }

    /**
     * Two things the supplier's invoice does not say: how many really arrived (stock and batches follow that,
     * the bill stays on the invoice quantity) and any promo, the discount the supplier gave off each unit's price.
     */
    private function arrival(User $user, array $line, array $item): array
    {
        $received = Quantity::normalize((string) ($item['received'] ?? ''));
        if ($received !== null && $received !== '') {
            if (! preg_match('/^\d{1,7}(\.\d{1,3})?$/', $received)) {
                $this->fail('items', "Quantity received for {$line['name']} must be a number.");
            }
            if ($this->milli($received) % 1000 !== 0 && ! $this->settings->get($user->business_id, 'decimal_quantity')) {
                $this->fail('items', 'Decimal quantities are switched off in Settings.');
            }
            $line['received_quantity'] = $received;
            $line['base_units'] = number_format($this->milli($received) * $line['units_per_bulk'] / 1000, 3, '.', '');
        }

        $typed = trim((string) ($item['promo'] ?? ''));
        $promo = $typed === '' ? 0 : (Money::fromInput($typed) ?? $this->fail('items', "The promo for {$line['name']} must be an amount in naira."));
        if ($promo < 0 || $promo > $line['unit_cost']) {
            $this->fail('items', "The promo for {$line['name']} cannot be more than its price.");
        }
        $line['promo'] = $promo;
        $line['line_total'] = intdiv(($line['unit_cost'] - $promo) * $this->milli($line['quantity']) + 500, 1000);

        return $line;
    }

    private function excise(array $item): int
    {
        $typed = trim((string) ($item['excise'] ?? ''));

        return $typed === '' ? 0 : (Money::fromInput($typed) ?? $this->fail('items', 'The excise tax must be an amount in naira.'));
    }

    /**
     * Subtotal is the goods alone (the supplier's "rebate value base"). Excise is added to it,
     * and tax (VAT) is charged on top of both.
     *
     * @return array{subtotal: int, tax_rate: string, tax: int, total: int, excise?: int}
     */
    public function totals(array $lines, ?string $taxRate): array
    {
        $subtotal = array_sum(array_column($lines, 'line_total'));
        $rate = Quantity::normalize($taxRate ?? '') ?? '0';
        if ((float) $rate > 100) {
            $this->fail('tax_rate', 'Tax cannot be above 100%.');
        }
        $excise = array_sum(array_map(fn ($l) => intdiv(($l['excise_each'] ?? 0) * $this->milli($l['quantity']) + 500, 1000), $lines));
        $sum = TaxCalculator::compute($subtotal + $excise, $rate, 'exclusive');

        return ['subtotal' => $subtotal, 'tax_rate' => $rate, 'tax' => $sum['tax'], 'total' => $sum['total']] + ($excise ? ['excise' => $excise] : []);
    }

    /** Dates and the supplier's invoice number. */
    public function checkPaperwork(User $user, int $supplierId, string $date, ?string $due, ?string $invoiceNo): void
    {
        if ($date > $this->today($user->business_id)) {
            $this->fail('purchase_date', 'That date cannot be in the future.');
        }
        $this->checkDue($date, $due);
        $this->checkInvoiceNo($supplierId, $invoiceNo);
    }

    private function post(User $user, Supplier $supplier, array $data, array $lines, array $sum, int $paid, bool $settled = false): Purchase
    {
        $purchase = Purchase::create([
            'store_id' => $user->store()?->id,
            'supplier_id' => $supplier->id,
            'purchase_order_id' => $data['purchase_order_id'] ?? null,
            'user_id' => $user->id,
            'client_token' => $data['token'],
            'invoice_no' => $data['invoice_no'],
            'purchase_date' => $data['purchase_date'],
            'due_date' => $data['due_date'],
            'notes' => $data['notes'],
            'amount_paid' => $paid,
        ] + $sum);
        $number = 'PUR-'.str_replace('-', '', $data['purchase_date']).'-'.str_pad((string) $purchase->id, 4, '0', STR_PAD_LEFT);
        $purchase->update(['number' => $number, 'invoice_no' => $data['invoice_no'] ?: $number]);

        foreach ($lines as $line) {
            $this->receive($user, $purchase, $line);
            $this->takeCost($user, $purchase, $line);
        }
        if ($paid > 0 && ! $settled) {
            $this->addPayment($user, $purchase, $paid, $data['method'], $data['reference'], 'new-'.$data['token']);
            $this->till($user, $purchase, $paid, $data);
        }
        ActivityLogger::log('create', 'Purchases', "Recorded {$purchase->number} from {$supplier->name}"
            .($settled ? ' (paid in advance)' : ': '.Money::format($purchase->total).', paid '.Money::format($paid)), $user);

        return $purchase;
    }

    /**
     * Money to the supplier, or money coming back when they owe us.
     *
     * @param  array{token: string, amount: ?string, method: ?string, reference: ?string, auth_code: ?string, from_till?: mixed}  $data
     */
    public function pay(User $user, Purchase $purchase, array $data): void
    {
        abort_unless($user->hasPermission('purchases.edit'), 403, 'Your role may not record supplier payments.');

        if (PurchasePayment::where('client_token', $data['token'])->exists()) {
            return;
        }
        $amount = Money::fromInput($data['amount']) ?? $this->fail('amount', 'Enter the amount.');
        $this->checkMethod($user, $data['method']);
        $this->checkAmount($purchase, $amount); // before spending a one-time code
        $this->checkCode($user, $data['auth_code']);

        try {
            DB::transaction(function () use ($user, $purchase, $data, $amount) {
                $purchase = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
                $this->checkAmount($purchase, $amount);
                $signed = $purchase->balance() > 0 ? $amount : -$amount;

                $this->addPayment($user, $purchase, $signed, $data['method'], $data['reference'], $data['token']);
                $purchase->update(['amount_paid' => $purchase->amount_paid + $signed]);
                $this->till($user, $purchase, $signed, $data);

                ActivityLogger::log('payment', 'Purchases', Money::format($amount).($signed > 0 ? ' paid' : ' received back')
                    ." by {$data['method']} on {$purchase->number} ({$purchase->supplier->name})", $user);
            });
        } catch (UniqueConstraintViolationException) {
            // The same payment arrived twice at once; the first one stands.
        }
    }

    /** @param  array{token: string, reason: string, note: ?string, qty: array, auth_code: ?string}  $data */
    public function giveBack(User $user, Purchase $purchase, array $data): PurchaseReturn
    {
        abort_unless($user->hasPermission('purchases.edit'), 403, 'Your role may not send goods back to a supplier.');

        if ($existing = PurchaseReturn::where('client_token', $data['token'])->first()) {
            return $existing;
        }
        $this->returnLines($user, $purchase, $data['qty']); // before spending a one-time code
        $this->checkCode($user, $data['auth_code']);

        try {
            return DB::transaction(function () use ($user, $purchase, $data) {
                $purchase = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
                $lines = $this->returnLines($user, $purchase, $data['qty']);

                $return = PurchaseReturn::create([
                    'purchase_id' => $purchase->id,
                    'user_id' => $user->id,
                    'client_token' => $data['token'],
                    'reason' => $data['reason'],
                    'note' => $data['note'],
                    'returned_at' => now(),
                ]);
                foreach ($lines as $line) {
                    $this->sendBack($user, $return, $line['item'], $line['milli']);
                }

                // Value everything sent back so far as a share of the total, so tax follows it and all of it adds up exactly.
                $items = $purchase->items()->get();
                $all = $items->every(fn ($i) => $this->milli($i->returned_quantity) >= min($this->milli($i->quantity), (int) round($i->received() * 1000)));
                $gross = $items->sum(fn ($i) => (int) round(($i->line_total + $i->excise()) * ($this->milli($i->returned_quantity) / $this->milli($i->quantity))));
                $base = $purchase->subtotal + $purchase->excise;
                $after = $all || $base === 0 ? $purchase->total : (int) round($purchase->total * ($gross / $base));
                $value = max(0, $after - $purchase->returned_total);

                $return->update(['number' => 'RTS-'.str_pad((string) $return->id, 6, '0', STR_PAD_LEFT), 'value' => $value]);
                $purchase->update(['returned_total' => $purchase->returned_total + $value]);

                ActivityLogger::log('return', 'Purchases', "{$return->number}: goods worth ".Money::format($value)." sent back to {$purchase->supplier->name} on {$purchase->number}. Reason: "
                    .PurchaseReturn::REASONS[$data['reason']], $user);

                return $return;
            });
        } catch (UniqueConstraintViolationException $e) {
            return PurchaseReturn::where('client_token', $data['token'])->first() ?? throw $e;
        }
    }

    /** Only the paperwork: stock and money have already moved. */
    public function update(User $user, Purchase $purchase, array $data): void
    {
        $this->checkDue($purchase->purchase_date->toDateString(), $data['due_date']);
        $this->checkInvoiceNo($purchase->supplier_id, $data['invoice_no'], $purchase->id);
        $purchase->update(['invoice_no' => $data['invoice_no'] ?: $purchase->number, 'due_date' => $data['due_date'], 'notes' => $data['notes']]);
        ActivityLogger::log('update', 'Purchases', "Edited {$purchase->number}", $user);
    }

    /** A product (and variant, and crate/pack size) with a quantity and what each one cost. */
    public function line(User $user, array $item): array
    {
        $product = Product::with(['variants', 'bulkPrices'])->where('status', 'active')->find($item['product_id'])
            ?? $this->fail('items', 'One of the products is no longer available.');
        $variant = $product->has_variants
            ? ($product->variants->firstWhere('id', (int) $item['variant_id']) ?? $this->fail('items', "Choose which {$product->name}."))
            : null;
        $tier = $item['bulk_id'] ? ($product->bulkPrices->firstWhere('id', (int) $item['bulk_id']) ?? $this->fail('items', "That pack size of {$product->name} no longer exists.")) : null;
        $name = $product->name.($variant ? ' ('.$variant->label().')' : '');

        // A drink bought in cartons but sold in smaller packs: the plain choice is the carton, worth that many packs.
        $carton = ! $tier && $product->purchase_pack_size > 1;

        return $this->priced($user, $product, $variant, $name, $tier?->bulk_unit ?? ($carton ? ($product->purchase_pack_unit ?: 'Carton') : $product->unit),
            $tier?->units_per_bulk ?? ($carton ? (int) $product->purchase_pack_size : 1), $tier?->price, $item);
    }

    /**
     * What arrived against an order line. The pack size is the one that was ordered, even if the
     * product's pack sizes have been edited since.
     */
    public function arrived(User $user, PurchaseOrderItem $ordered, array $item): array
    {
        $product = Product::with(['variants', 'bulkPrices'])->where('status', 'active')->find($ordered->product_id)
            ?? $this->fail('items', "{$ordered->name} is no longer on sale. Make it active again, or enter 0.");
        $variant = $product->has_variants
            ? ($product->variants->firstWhere('id', $ordered->product_variant_id) ?? $this->fail('items', "{$ordered->name} no longer exists. Enter 0 for it."))
            : null;
        $per = $ordered->units_per_bulk;
        $tier = $per > 1 ? $product->bulkPrices->first(fn ($t) => $t->bulk_unit === $ordered->unit && (int) $t->units_per_bulk === $per) : null;

        return $this->priced($user, $product, $variant, $ordered->name, $ordered->unit, $per, $tier?->price, $item);
    }

    private function priced(User $user, Product $product, ?ProductVariant $variant, string $name, string $unit, int $per, ?int $packPrice, array $item): array
    {
        $quantity = Quantity::normalize($item['qty']);
        if ($quantity === null || ! preg_match('/^\d{1,7}(\.\d{1,3})?$/', $quantity) || $this->milli($quantity) === 0) {
            $this->fail('items', "Enter a quantity above zero for {$name}.");
        }
        $milli = $this->milli($quantity);
        if ($milli % 1000 !== 0 && ! $this->settings->get($user->business_id, 'decimal_quantity')) {
            $this->fail('items', 'Decimal quantities are switched off in Settings.');
        }
        $cost = Money::fromInput($item['cost']) ?? $this->fail('items', "Enter what each {$name} cost.");

        return [
            'product_id' => $product->id,
            'product_variant_id' => $variant?->id,
            'name' => $name,
            'unit' => $unit,
            'units_per_bulk' => $per,
            'quantity' => $quantity,
            'base_units' => number_format($milli * $per / 1000, 3, '.', ''),
            'unit_cost' => $cost,
            'selling_price' => $packPrice ?? ($variant?->selling_price ?? $product->selling_price) * $per,
            'line_total' => intdiv($cost * $milli + 500, 1000),
            'batch_no' => trim((string) ($item['batch_no'] ?? '')) ?: null,
            'expiry_date' => ($item['expiry_date'] ?? null) ?: null,
        ];
    }

    /** Everything that can be bought in, keyed "product:variant:pack", with what one cost last. */
    public function choices(int $businessId, bool $activeOnly = true): array
    {
        $bulk = (bool) $this->settings->get($businessId, 'bulk_sale');
        $choices = [];
        foreach (Product::with(['variants', 'bulkPrices'])->when($activeOnly, fn ($q) => $q->where('status', 'active'))->orderBy('name')->get() as $p) {
            foreach ($p->has_variants ? $p->variants : [null] as $v) {
                $name = $p->name.($v ? ' ('.$v->label().')' : '');
                $cost = $v?->cost ?? $p->cost;
                $carton = $p->purchase_pack_size > 1;
                $choices["{$p->id}:".($v?->id).':'] = $carton
                    ? ['label' => "{$name} — ".($p->purchase_pack_unit ?: 'Carton')." of {$p->purchase_pack_size} {$p->unit}", 'cost' => $cost * $p->purchase_pack_size]
                    : ['label' => "{$name} — {$p->unit}", 'cost' => $cost];
                foreach ($bulk && $p->allow_bulk_sale ? $p->bulkPrices : [] as $tier) {
                    $choices["{$p->id}:".($v?->id).":{$tier->id}"] = ['label' => "{$name} — {$tier->bulk_unit} of {$tier->units_per_bulk}", 'cost' => $cost * $tier->units_per_bulk];
                }
            }
        }

        return $choices;
    }

    /** Form rows ("what" = product:variant:pack) into the items line() expects; unused rows are dropped. */
    public function rows(array $rows): array
    {
        $items = [];
        foreach ($rows as $row) {
            if (empty($row['what'])) {
                continue;
            }
            [$product, $variant, $tier] = explode(':', $row['what']);
            $items[] = ['product_id' => (int) $product, 'variant_id' => $variant ?: null, 'bulk_id' => $tier ?: null,
                'qty' => (string) ($row['qty'] ?? ''), 'cost' => (string) ($row['cost'] ?? ''), 'excise' => (string) ($row['excise'] ?? ''),
                'received' => (string) ($row['received'] ?? ''), 'promo' => (string) ($row['promo'] ?? ''),
                'batch_no' => $row['batch_no'] ?? null, 'expiry_date' => $row['expiry_date'] ?? null];
        }

        return $items ?: $this->fail('items', 'Add at least one product.');
    }

    private function receive(User $user, Purchase $purchase, array $line): void
    {
        $item = $purchase->items()->create($line);
        $this->moveStock($item, (float) $item->base_units);

        $tracked = (bool) $this->settings->get($user->business_id, 'track_batches');
        if (! $tracked && ! $item->batch_no && ! $item->expiry_date) {
            return;
        }
        $batch = Batch::create([
            'product_id' => $item->product_id,
            'product_variant_id' => $item->product_variant_id,
            'purchase_id' => $purchase->id,
            'purchase_item_id' => $item->id,
            'batch_no' => $item->batch_no,
            'quantity' => $item->base_units,
            'expiry_date' => $item->expiry_date,
        ]);
        if (! $batch->batch_no && $tracked) {
            $number = 'B-'.$purchase->purchase_date->format('ymd').'-'.str_pad((string) $batch->id, 3, '0', STR_PAD_LEFT);
            $batch->update(['batch_no' => $number]);
            $item->update(['batch_no' => $number]);
        }
    }

    /** @return list<array{item: PurchaseItem, milli: int}> */
    private function returnLines(User $user, Purchase $purchase, array $quantities): array
    {
        $items = $purchase->items()->get();
        $lines = [];
        foreach ($quantities as $id => $raw) {
            if (! is_scalar($raw) || trim((string) $raw) === '') {
                continue;
            }
            $item = $items->firstWhere('id', (int) $id) ?? $this->fail('qty', 'That item is not on this purchase.');
            $text = Quantity::normalize($raw);
            if ($text === null || ! preg_match('/^\d{1,7}(\.\d{1,3})?$/', $text)) {
                $this->fail('qty', "The quantity for {$item->name} must be a number.");
            }
            $milli = $this->milli($text);
            if ($milli === 0) {
                continue;
            }
            if ($milli % 1000 !== 0 && ! $this->settings->get($user->business_id, 'decimal_quantity') && $this->milli($item->quantity) % 1000 === 0) {
                $this->fail('qty', 'Decimal quantities are switched off in Settings.');
            }
            $left = min($this->milli($item->quantity), (int) round($item->received() * 1000)) - $this->milli($item->returned_quantity);
            if ($milli > $left) {
                $this->fail('qty', 'Only '.$this->number($left)." of {$item->name} can still be sent back.");
            }
            $lines[] = ['item' => $item, 'milli' => $milli];
        }

        return $lines ?: $this->fail('qty', 'Enter a quantity for at least one item.');
    }

    private function sendBack(User $user, PurchaseReturn $return, PurchaseItem $item, int $milli): void
    {
        $units = $milli * $item->units_per_bulk / 1000;
        $item->update(['returned_quantity' => number_format(($this->milli($item->returned_quantity) + $milli) / 1000, 3, '.', '')]);
        $return->items()->create(['purchase_item_id' => $item->id, 'quantity' => number_format($milli / 1000, 3, '.', '')]);

        $left = $this->moveStock($item, -$units);
        if ($left < 0 && ! $this->settings->get($user->business_id, 'negative_stock')) {
            $this->fail('qty', "Only {$this->number($this->milli($left + $units))} of {$item->name} are in stock, so that many cannot be sent back.");
        }
        Batch::where('purchase_item_id', $item->id)->update(['quantity' => DB::raw('ROUND(quantity - '.sprintf('%.3F', $units).', 3)')]);
    }

    /** Add (or take off) base units; returns what is then on the shelf. */
    public function moveStock(PurchaseItem|SupplyItem $item, float $units): float
    {
        $change = ['stock' => DB::raw('ROUND(stock + '.sprintf('%.3F', $units).', 3)')];
        Product::withTrashed()->whereKey($item->product_id)->update($change);
        if ($item->product_variant_id) {
            ProductVariant::whereKey($item->product_variant_id)->update($change);

            return (float) ProductVariant::whereKey($item->product_variant_id)->value('stock');
        }

        return (float) Product::withTrashed()->whereKey($item->product_id)->value('stock');
    }

    private function addPayment(User $user, Purchase $purchase, int $amount, string $method, ?string $reference, string $token): void
    {
        $purchase->payments()->create([
            'user_id' => $user->id,
            'client_token' => $token,
            'amount' => $amount,
            'method' => $method,
            'reference' => $reference,
            'paid_at' => now(),
        ]);
    }

    /** Cash paid to a supplier from the till (or put back into it when they refund). */
    private function till(User $user, Purchase $purchase, int $paid, array $data): void
    {
        if (empty($data['from_till']) || $data['method'] !== 'Cash' || ! $this->settings->get($user->business_id, 'cash_register')) {
            return;
        }
        Register::openFor($user, $purchase->store_id)->entries()->create([
            'user_id' => $user->id,
            'type' => $paid > 0 ? 'paid_out' : 'paid_in',
            'method' => 'Cash',
            'amount' => -$paid,
            'note' => Str::limit("Supplier: {$purchase->supplier->name} ({$purchase->number})", 200),
        ]);
    }

    private function checkAmount(Purchase $purchase, int $amount): void
    {
        $left = abs($purchase->balance());
        if ($left === 0) {
            $this->fail('amount', 'Nothing is owed on this purchase.');
        }
        if ($amount <= 0 || $amount > $left) {
            $this->fail('amount', 'Enter an amount up to '.Money::format($left).'.');
        }
    }

    private function checkMethod(User $user, ?string $method): void
    {
        if (! in_array($method, $this->checkout->payOutMethods($user->business_id), true)) {
            $this->fail('method', 'Choose an enabled payment method.');
        }
    }

    public function checkCode(User $user, ?string $code): void
    {
        if ($this->codes->required($user, 'purchase') && ! $this->codes->verify($user, 'purchase', (string) $code)) {
            $this->fail('auth_code', 'Enter a valid authorization code for purchases.');
        }
    }

    private function checkDue(string $date, ?string $due): void
    {
        if ($due && $due < $date) {
            $this->fail('due_date', 'The due date cannot be before the purchase date.');
        }
    }

    /** The same supplier invoice entered twice would put the same drinks into stock twice. */
    private function checkInvoiceNo(int $supplierId, ?string $invoiceNo, ?int $ignore = null): void
    {
        $found = $invoiceNo ? Purchase::where('supplier_id', $supplierId)->where('invoice_no', $invoiceNo)->when($ignore, fn ($q) => $q->whereKeyNot($ignore))->first() : null;
        if ($found) {
            $this->fail('invoice_no', "This supplier's invoice {$invoiceNo} is already recorded as {$found->number}.");
        }
    }

    private function milli(string|int|float $quantity): int
    {
        return (int) round((float) $quantity * 1000);
    }

    private function number(int $milli): string
    {
        return rtrim(rtrim(number_format($milli / 1000, 3, '.', ''), '0'), '.');
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
