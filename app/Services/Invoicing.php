<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\DeliveryNote;
use App\Models\Driver;
use App\Models\Invoice;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Invoices and Delivery Notes (spec Sections 8 and 21).
 * Client's practice: drinks leave first and are paid for at delivery. So issuing an invoice is a
 * sale on credit (stock goes out, the customer owes) and raises the delivery note with it.
 * Payments, returns and refunds then work on that sale like any other.
 */
class Invoicing
{
    public function __construct(private Settings $settings, private Checkout $checkout, private Returns $returns, private Deliveries $deliveries) {}

    public function today(int $businessId): string
    {
        return Carbon::now($this->settings->get($businessId, 'timezone'))->toDateString();
    }

    /**
     * @param  array{token: string, customer_id: int, items: array, order_channel: string, due_date: string,
     *     delivery_address: ?string, terms: ?string, notes: ?string, auth_code: ?string, driver_id?: ?int, discount_percent?: ?string}  $data
     */
    public function create(User $user, array $data, bool $draft): Invoice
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

        try {
            if ($draft) {
                $this->checkout->quote($user, $data['items'], $fields['discount_percent'], $fields['customer_id']); // refuse a draft that could never be issued
                $invoice = $this->store($fields + ['draft_items' => $data['items'], 'draft_driver_id' => $this->driverFor($user, $data)]);
                ActivityLogger::log('create', 'Invoices', "Saved draft {$invoice->number} for {$invoice->buyerName()}", $user);

                return $invoice;
            }

            $invoice = null;
            $driverId = $this->driverFor($user, $data);
            $this->sell($user, $fields, $data['items'], 'inv-'.$data['token'], $data['auth_code'] ?? null,
                function (Sale $sale) use ($user, $fields, $driverId, &$invoice) {
                    $invoice = $this->store($fields + ['sale_id' => $sale->id]);
                    $this->raise($user, $invoice);
                    $this->sendOut($user, $sale, $invoice, $driverId);
                    ActivityLogger::log('create', 'Invoices', "Issued {$invoice->number} ({$sale->number}) to {$invoice->buyerName()} for ".money($sale->total), $user);
                });

            return $invoice ?? Invoice::where('client_token', $data['token'])->firstOrFail();
        } catch (UniqueConstraintViolationException $e) {
            return Invoice::where('client_token', $data['token'])->first() ?? throw $e;
        }
    }

    /** Turn a draft into a real invoice: drinks go out at today's prices. */
    public function issue(User $user, Invoice $invoice, ?string $code): Invoice
    {
        if (! $invoice->isDraft()) {
            return $invoice;
        }
        $fields = $invoice->only('customer_id', 'order_channel', 'discount_percent', 'buyer_name', 'buyer_phone', 'buyer_address') + ['due_date' => $invoice->due_date->toDateString()];
        $driverId = $invoice->draft_driver_id;

        $this->sell($user, $fields, $invoice->draft_items, 'inv-draft-'.$invoice->id, $code, function (Sale $sale) use ($user, $invoice, $driverId) {
            // Only if nobody issued or deleted it meanwhile.
            $claimed = Invoice::whereKey($invoice->id)->whereNull('sale_id')->update([
                'sale_id' => $sale->id,
                'invoice_date' => $this->today($user->business_id),
                'draft_items' => null,
                'draft_driver_id' => null,
            ]);
            if (! $claimed) {
                $this->fail('invoice', 'This draft changed while you were working on it. Check it and try again.');
            }
            $invoice->refresh();
            $this->raise($user, $invoice);
            $this->sendOut($user, $sale, $invoice, Driver::whereKey($driverId)->where('is_active', true)->value('id'));
            ActivityLogger::log('create', 'Invoices', "Issued {$invoice->number} ({$sale->number}) to {$invoice->buyerName()} for ".money($sale->total), $user);
        });

        return $invoice->refresh();
    }

    /** A draft can change completely. Once issued, only the details that move neither stock nor money. */
    public function update(User $user, Invoice $invoice, array $data): void
    {
        if ($invoice->isDraft()) {
            $fields = $this->fields($user, $data);
            $this->checkout->quote($user, $data['items'], $fields['discount_percent'], $fields['customer_id']);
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

    private function sell(User $user, array $fields, array $items, string $token, ?string $code, \Closure $then): void
    {
        // A one-time customer cannot owe anything (nothing is kept about them), so that invoice is paid in full.
        $oneTime = empty($fields['customer_id']);
        $this->checkout->complete($user, [
            'token' => $token,
            'items' => $items,
            'customer_id' => $fields['customer_id'],
            'discount_type' => 'percent',
            'discount_value' => $fields['discount_percent'],
            'method' => $oneTime ? 'Cash' : Checkout::CREDIT,
            'amount_paid' => $oneTime ? '' : '0',
            'due_date' => $fields['due_date'],
            'auth_code' => $oneTime ? null : $code,
            'note' => 'Invoice',
        ], $then);
    }

    private function fields(User $user, array $data): array
    {
        $customer = empty($data['customer_id']) ? null : (Customer::find($data['customer_id']) ?? $this->fail('customer_id', 'That customer was not found.'));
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
