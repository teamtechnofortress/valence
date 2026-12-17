<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\DeliveryNote;
use App\Models\Driver;
use App\Models\Invoice;
use App\Models\Register;
use App\Models\Sale;
use App\Models\User;
use App\Rules\NigerianPhone;
use App\Support\Money;
use App\Support\Quantity;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Invoices and Delivery Notes (spec Sections 8 and 21).
 * Client's practice: an invoice is sent first and the order is filled only once it is paid. Marking it
 * paid makes a normal paid sale (stock goes out) and raises the delivery note; returns and refunds
 * then work on that sale like any other. Older invoices made as credit sales carry on as before.
 */
class Invoicing
{
    public function __construct(private Settings $settings, private Checkout $checkout, private Returns $returns, private Deliveries $deliveries) {}

    public function today(int $businessId): string
    {
        return Carbon::now($this->settings->get($businessId, 'timezone'))->toDateString();
    }

    /**
     * An invoice only asks for payment: stock, money and deliveries are untouched until markPaid().
     *
     * @param  array{token: string, customer_id: ?int, items: array, order_channel: string, due_date: string,
     *     delivery_address: ?string, terms: ?string, notes: ?string, driver_id?: ?int, discount_percent?: ?string}  $data
     */
    public function create(User $user, array $data): Invoice
    {
        // The same form submitted twice is the same invoice.
        if ($existing = Invoice::withTrashed()->where('client_token', $data['token'])->first()) {
            return $existing;
        }
        $fields = $this->fields($user, $data) + [
            'store_id' => $user->store()?->id,
            'user_id' => $user->id,
            'client_token' => $data['token'],
            'invoice_date' => $this->today($user->business_id),
        ];
        $priced = $this->priced($user, $data['items'], $fields);

        try {
            $invoice = $this->store($fields + $priced + ['draft_items' => $data['items'], 'draft_driver_id' => $this->driverFor($user, $data)]);
        } catch (UniqueConstraintViolationException $e) {
            return Invoice::where('client_token', $data['token'])->first() ?? throw $e;
        }
        ActivityLogger::log('create', 'Invoices', "Issued {$invoice->number} to {$invoice->buyerName()} for ".money($invoice->quoted_total).', awaiting payment', $user);

        return $invoice;
    }

    /**
     * The customer has paid: the drinks leave stock, the money is recorded and the delivery note is raised.
     * A part payment leaves the rest owing under Credits; anything above the total is kept as their balance.
     *
     * @param  array{method: string, type?: ?string, amount?: ?string}  $payment  amount blank means exactly the total
     */
    public function markPaid(User $user, Invoice $invoice, array $payment): Invoice
    {
        if (! $invoice->isAwaitingPayment()) {
            return $invoice;
        }
        $method = (string) ($payment['method'] ?? '');
        if (! in_array($method, $this->paymentMethods($user->business_id), true)) {
            $this->fail('method', 'Choose how the customer paid.');
        }
        DB::transaction(fn () => $this->receive($user, $invoice, $method, $payment));

        return $invoice->refresh();
    }

    private function receive(User $user, Invoice $invoice, string $method, array $payment): void
    {
        $quote = $invoice->quote;
        $driverId = $invoice->draft_driver_id;
        $total = $invoice->quoted_total
            ?? $this->checkout->quote($user, $invoice->draft_items, $invoice->discount_percent, $invoice->customer_id)['total'];

        $part = ($payment['type'] ?? 'full') === 'part';
        $typed = trim((string) ($payment['amount'] ?? ''));
        $amount = $typed === '' && ! $part ? $total
            : Money::parse(Quantity::normalize($typed) ?? $this->fail('amount', 'Enter the amount received.'));
        if ($part && ($amount <= 0 || $amount >= $total)) {
            $this->fail('amount', 'A part payment is more than nothing and less than '.money($total).'.');
        }
        if (! $part && $amount < $total) {
            $this->fail('amount', 'That is less than '.money($total).'. Choose Part payment to leave the rest owing.');
        }
        $extra = max(0, $amount - $total);

        // Owing or holding money needs a customer to hold it against.
        $customerId = $invoice->customer_id;
        if (! $customerId && ($part || $extra > 0)) {
            $customerId = $this->saveBuyer($invoice)->id;
        }
        $today = $this->today($user->business_id);

        $this->checkout->complete($user, [
            'token' => 'inv-draft-'.$invoice->id,
            'items' => $invoice->draft_items,
            'customer_id' => $customerId,
            'discount_type' => 'percent',
            'discount_value' => $invoice->discount_percent,
            'method' => $method,
            'amount_paid' => Money::toInput(min($amount, $total)),
            'on_credit' => $part,
            'due_date' => max($today, $invoice->due_date->toDateString()),
            'note' => 'Invoice',
        ], function (Sale $sale) use ($user, $invoice, $driverId, $customerId, $method, $extra) {
            // Only if nobody paid or deleted it meanwhile.
            $claimed = Invoice::whereKey($invoice->id)->whereNull('sale_id')
                ->update(['sale_id' => $sale->id, 'customer_id' => $customerId, 'draft_items' => null, 'draft_driver_id' => null]);
            if (! $claimed) {
                $this->fail('invoice', 'This invoice changed while you were working on it. Check it and try again.');
            }
            $invoice->refresh();
            if ($extra > 0) {
                $this->keep($user, $sale, $method, $extra);
            }
            $this->raise($user, $invoice);
            $this->sendOut($user, $sale, $invoice, Driver::whereKey($driverId)->where('is_active', true)->value('id'));
            $owed = $sale->total - $sale->amount_paid;
            ActivityLogger::log('payment', 'Invoices', "{$invoice->number} ".($owed > 0 ? 'part paid' : 'marked paid')." ({$sale->number}), ".money($sale->amount_paid + $extra)
                .($owed > 0 ? ', '.money($owed).' owing' : '').($extra > 0 ? ', '.money($extra).' kept as balance' : ''), $user);
        }, $quote ? [
            'prices' => array_column($quote['lines'], 'unit_price'),
            'discount' => $quote['discount'],
            'tax' => ['name' => $quote['tax_name'], 'rate' => $quote['tax_rate'], 'mode' => $quote['tax_mode']],
        ] : null);
    }

    /** A one-time buyer who owes or has paid extra joins the customer list, without making a second copy. */
    private function saveBuyer(Invoice $invoice): Customer
    {
        $phone = NigerianPhone::normalize($invoice->buyer_phone) ?? $invoice->buyer_phone;

        return Customer::where('name', $invoice->buyer_name)->where('phone', $phone)->first()
            ?? Customer::create(['name' => $invoice->buyer_name, 'phone' => $phone, 'status' => 'active', 'type' => 'customer']);
    }

    /** Money above the total: recorded as taken today, and held for the customer to spend later. */
    private function keep(User $user, Sale $sale, string $method, int $extra): void
    {
        $money = ['method' => $method, 'amount' => $extra, 'user_id' => $user->id];
        $sale->payments()->create($money + ['is_deposit' => true]);
        if ($this->settings->get($user->business_id, 'cash_register')) {
            $sale->registerEntries()->create($money + ['register_id' => Register::openFor($user, $sale->store_id)->id]);
        }
        Customer::whereKey($sale->customer_id)->increment('store_credit', $extra);
    }

    /** @return list<string> ways an invoice can be paid: money in hand, never more credit */
    public function paymentMethods(int $businessId): array
    {
        return array_values(array_diff($this->checkout->methods($businessId), [Checkout::CREDIT, 'Split Payment', 'Wallet']));
    }

    /** @return array{quote: array, quoted_total: int} */
    private function priced(User $user, array $items, array $fields): array
    {
        $quote = $this->checkout->quote($user, $items, $fields['discount_percent'], $fields['customer_id']);
        $quote['lines'] = array_map(fn ($line) => array_diff_key($line, ['product' => 1, 'variant' => 1]), $quote['lines']);

        return ['quote' => $quote, 'quoted_total' => $quote['total']];
    }

    /** A draft can change completely. Once issued, only the details that move neither stock nor money. */
    public function update(User $user, Invoice $invoice, array $data): void
    {
        if ($invoice->isAwaitingPayment()) {
            $fields = $this->fields($user, $data);
            $fields += $this->priced($user, $data['items'], $fields);
            if (array_key_exists('driver_id', $data)) {
                $fields['draft_driver_id'] = $this->driverFor($user, $data);
            }
            $invoice->update($fields + ['draft_items' => $data['items']]);
        } else {
            if (! $invoice->isLive()) {
                $this->fail('invoice', 'This invoice is closed and can no longer be edited.');
            }
            if ($data['due_date'] < $invoice->invoice_date->toDateString()) {
                $this->fail('due_date', 'The due date cannot be before the invoice date.');
            }
            DB::transaction(function () use ($invoice, $data) {
                $invoice->update(['order_channel' => $data['order_channel'], 'due_date' => $data['due_date'], 'notes' => $data['notes'],
                    'pay_to' => array_key_exists('pay_to', $data) ? $data['pay_to'] : $invoice->pay_to]);
                $invoice->sale->credit?->update(['due_date' => $data['due_date']]);
            });
        }
        ActivityLogger::log('update', 'Invoices', "Edited {$invoice->number}", $user);
    }

    /** Only while nothing has been paid: the drinks go back into stock and the debt is cleared. */
    public function cancel(User $user, Invoice $invoice): void
    {
        // The client's rule: the owner and the manager cancel or change invoices.
        abort_unless($user->hasPermission('invoices.edit'), 403, 'Your role may not cancel invoices.');

        if (! $invoice->isLive()) {
            $this->fail('invoice', 'This invoice cannot be cancelled.');
        }
        $sale = $invoice->sale->load(['items', 'credit']);
        if ($sale->moneyReceived() > 0) {
            $this->fail('invoice', 'Money has been paid on this invoice. Use Returns & Cancellations on the sale instead.');
        }

        $this->returns->write($user, $sale, [
            'token' => 'invoice-cancel-'.$invoice->id,
            'reason' => 'customer_cancelled',
            'note' => "Cancelled invoice {$invoice->number}",
            'qty' => $sale->items->mapWithKeys(fn ($item) => [
                $item->id => number_format((float) $item->quantity - (float) $item->returned_quantity, 3, '.', ''),
            ])->all(),
        ]);
        ActivityLogger::log('cancel', 'Invoices', "Cancelled {$invoice->number}", $user);
    }

    /** Drafts and closed invoices only; a live invoice has drinks and money behind it. */
    public function delete(User $user, Invoice $invoice): void
    {
        if ($invoice->isLive()) {
            $this->fail('invoice', 'Cancel the invoice first. One with payments on it is kept for the record.');
        }
        DB::transaction(function () use ($invoice) {
            $invoice->deliveryNote?->delete();
            $invoice->delete();
        });
        ActivityLogger::log('delete', 'Invoices', "Deleted {$invoice->number}", $user);
    }

    /** A delivery starts when there is somewhere to take the drinks or someone to take them. */
    private function sendOut(User $user, Sale $sale, Invoice $invoice, ?int $driverId): void
    {
        if ($invoice->delivery_address || $driverId) {
            $this->deliveries->create($user, $sale->fresh(), ['driver_id' => $driverId, 'address' => $invoice->delivery_address]);
        }
    }

    private function driverFor(User $user, array $data): ?int
    {
        if (empty($data['driver_id'])) {
            return null;
        }
        abort_unless($user->hasPermission('deliveries.manage'), 403, 'Your role may not assign drivers.');

        return Driver::whereKey($data['driver_id'])->where('is_active', true)->value('id')
            ?? $this->fail('driver_id', 'Choose an active driver.');
    }

    /** One live note per invoice, so the same drinks cannot be sent out twice. */
    public function raise(User $user, Invoice $invoice): ?DeliveryNote
    {
        if (! $this->settings->get($user->business_id, 'delivery_note')) {
            return null;
        }

        return DB::transaction(function () use ($user, $invoice) {
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if (! $invoice->isLive()) {
                $this->fail('invoice', 'A delivery note needs a live invoice.');
            }
            if ($note = $invoice->deliveryNote()->first()) {
                return $note;
            }
            $today = $this->today($user->business_id);
            $note = DeliveryNote::create([
                'invoice_id' => $invoice->id,
                'user_id' => $user->id,
                'noted_on' => $today,
                'delivery_address' => $invoice->delivery_address,
                'terms' => $invoice->terms,
            ]);
            $note->update(['number' => $this->number('DN', $today, $note->id)]);
            ActivityLogger::log('create', 'Invoices', "Raised delivery note {$note->number} for {$invoice->number}", $user);

            return $note;
        });
    }

    private function fields(User $user, array $data): array
    {
        $customer = empty($data['customer_id']) ? null : (Customer::find($data['customer_id']) ?? $this->fail('customer_id', 'That customer was not found.'));
        if ($customer?->isBlocked()) {
            $this->fail('customer_id', "{$customer->name} is blocked, so no invoice can be made for them.");
        }
        if ($data['due_date'] < $this->today($user->business_id)) {
            $this->fail('due_date', 'The due date cannot be in the past.');
        }

        return [
            'customer_id' => $customer?->id,
            'buyer_name' => $customer ? null : trim((string) ($data['buyer_name'] ?? '')),
            'buyer_phone' => $customer ? null : (trim((string) ($data['buyer_phone'] ?? '')) ?: null),
            'buyer_address' => $customer ? null : (trim((string) ($data['buyer_address'] ?? '')) ?: null),
            'order_channel' => $data['order_channel'],
            'discount_percent' => $data['discount_percent'] ?? null,
            'due_date' => $data['due_date'],
            'delivery_address' => $data['delivery_address'],
            'terms' => $data['terms'],
            'notes' => $data['notes'],
            'pay_to' => $data['pay_to'] ?? null,
        ];
    }

    private function store(array $fields): Invoice
    {
        $invoice = Invoice::create($fields);
        $invoice->update(['number' => $this->number('INV', $invoice->invoice_date->toDateString(), $invoice->id)]);

        return $invoice;
    }

    /** INV-YYYYMMDD-##### and DN-YYYYMMDD-##### (spec Section 21). */
    private function number(string $prefix, string $date, int $id): string
    {
        return $prefix.'-'.str_replace('-', '', $date).'-'.str_pad((string) $id, 5, '0', STR_PAD_LEFT);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
