<?php

namespace App\Services;

use App\Models\CustomerField;
use App\Models\Sale;
use App\Models\SavedSale;
use App\Models\User;

/**
 * A receipt or docket as plain rows, for the phone to show and send to a thermal printer.
 * What it says follows the website's printed receipt and the Receipts settings.
 */
class Slips
{
    /** @var list<array{kind: string, left: string, right: string}> */
    private array $rows = [];

    public function __construct(private Settings $settings, private Checkout $checkout) {}

    /** @return array{title: string, paper: int, rows: list<array{kind: string, left: string, right: string}>} */
    public function receipt(User $user, Sale $sale): array
    {
        $sale->load(['items', 'payments', 'credit', 'customer', 'user', 'store', 'refund', 'returns']);
        $get = fn (string $key) => $this->settings->get($user->business_id, $key);
        $this->rows = [];

        $this->heading($user, $get);
        if ($get('tax_id')) {
            $this->add('center', 'TIN: '.$get('tax_id'));
        }
        $this->add('rule');
        if ($sale->isRefunded()) {
            $this->add('strong', '*** REFUNDED '.fmt_date($sale->refund->refunded_at).' — '.money($sale->refund->amount).' returned ***');
        }
        if ($sale->status === 'cancelled') {
            $this->add('strong', '*** CANCELLED ***');
        }
        foreach ($sale->returns->where('value', '>', 0) as $return) {
            $this->add('strong', $return->number.': '.money($return->value).' returned '.fmt_date($return->returned_at));
        }
        $this->add('text', $sale->number);
        $this->add('text', fmt_datetime($sale->sold_at));
        $this->add('text', 'Served by '.$sale->user->name);
        if ($get('receipt_show_customer')) {
            $who = $sale->customer?->isSalesman() ? 'Salesman' : 'Customer';
            $this->add('text', $who.': '.($sale->customer?->name ?? 'Walk-in Customer').($sale->customer?->phone ? ' · '.$sale->customer->phone : ''));
            foreach ($sale->customer ? CustomerField::where('print_on_receipt', true)->orderBy('id')->get() : [] as $field) {
                if (($sale->customer->custom[$field->id] ?? null) !== null) {
                    $this->add('text', $field->label.': '.$field->display($sale->customer->custom[$field->id]));
                }
            }
        }
        $this->add('rule');
        foreach ($sale->items as $item) {
            $this->item($item->name, $item->quantity, $item->bulk_unit, $item->units_per_bulk, $item->unit_price, $item->line_total);
        }
        $this->add('rule');
        $this->add('pair', 'Total items', $this->quantity($sale->items->sum('quantity')));
        $this->add('pair', 'Subtotal', money($sale->subtotal));
        if ($sale->discount) {
            $this->add('pair', 'Discount', '-'.money($sale->discount));
        }
        if ($get('show_tax_on_receipt') && $sale->tax) {
            $this->add('pair', $sale->tax_name.' '.$this->quantity($sale->tax_rate).'%'.($sale->tax_mode === 'inclusive' ? ' (included)' : ''), money($sale->tax));
        }
        $this->add('total', 'TOTAL', money($sale->total));
        foreach ($sale->payments as $payment) {
            $this->add('pair', 'Paid — '.$payment->method, money($payment->amount));
        }
        if ($sale->change_given) {
            $this->add('pair', 'Tendered', money($sale->amount_tendered));
            $this->add('pair', 'Change', money($sale->change_given));
        }
        if ($sale->returned_total) {
            $this->add('pair', 'Less returns', '-'.money($sale->returned_total));
            $this->add('total', 'NET TOTAL', money($sale->netTotal()));
        }
        if ($sale->credit && ! $sale->isRefunded() && $sale->status !== 'cancelled') {
            $this->add('total', 'BALANCE OWED', money($sale->credit->outstanding()));
            $this->add('pair', 'Due', fmt_date($sale->credit->due_date->toDateString().' 12:00'));
        }
        if ($sale->note) {
            $this->add('rule');
            $this->add('text', $sale->note);
        }
        $this->closing($get('payment_instructions'), $get('receipt_footer'));

        $message = $this->receiptMessage($sale, $user->business->name);

        return $this->slip($sale->number, $get) + ['share_url' => self::whatsAppUrl($sale->customer?->phone, $message)];
    }

    /** @return array{title: string, paper: int, rows: list<array{kind: string, left: string, right: string}>} */
    public function docket(User $user, SavedSale $saved): array
    {
        $get = fn (string $key) => $this->settings->get($user->business_id, $key);
        $cart = $saved->cart;
        $quote = $this->checkout->quote($saved->user, $cart['items'], $cart['discount_value'] ?? null, $saved->customer_id, $cart['discount_type'] ?? 'percent');
        $this->rows = [];

        $this->add('strong', '*** DOCKET — NOT A RECEIPT ***');
        $this->heading($user, $get);
        $this->add('title', $saved->code);
        $this->add('rule');
        $this->add('text', fmt_datetime($saved->updated_at));
        $this->add('text', 'Prepared by '.$saved->user->name);
        $this->add('text', $saved->customer?->name ?? 'Walk-in Customer');
        $this->add('rule');
        foreach ($quote['lines'] as $line) {
            $this->item($line['name'], $line['quantity'], $line['bulk_unit'], $line['units_per_bulk'], $line['unit_price'], $line['line_total']);
        }
        $this->add('rule');
        $this->add('pair', 'Subtotal', money($quote['subtotal']));
        if ($quote['discount']) {
            $this->add('pair', 'Discount', '-'.money($quote['discount']));
        }
        if ($quote['tax']) {
            $this->add('pair', $quote['tax_name'], money($quote['tax']));
        }
        $this->add('total', 'TO PAY', money($quote['total']));
        $this->closing($get('payment_instructions'), 'Nothing is sold or set aside until this is paid for.');

        $message = $this->docketMessage($saved, $quote, $user->business->name);

        return $this->slip($saved->code, $get) + ['share_url' => self::whatsAppUrl($saved->customer?->phone, $message)];
    }

    /** The receipt as a WhatsApp message, the same from the website and the phone. */
    public function receiptMessage(Sale $sale, string $businessName): string
    {
        $owes = $sale->credit && ! $sale->isRefunded() && $sale->status !== 'cancelled';

        return "{$businessName}\nReceipt {$sale->number}\n".fmt_datetime($sale->sold_at)."\n"
            .($sale->customer ? $sale->customer->name."\n" : '')
            .$sale->items->map(fn ($item) => $this->messageLine($item->quantity, $item->name, $item->line_total))->implode("\n")
            ."\nTotal: ".money($sale->total)
            .($owes ? "\nBalance owed: ".money($sale->credit->outstanding()) : '')
            ."\nThank you!";
    }

    /** @param  array{lines: array<int, array<string, mixed>>, total: int}  $quote */
    public function docketMessage(SavedSale $saved, array $quote, string $businessName): string
    {
        return "{$businessName}\nDocket {$saved->code} — not a receipt\n"
            .collect($quote['lines'])->map(fn ($line) => $this->messageLine($line['quantity'], $line['name'], $line['line_total']))->implode("\n")
            ."\nTo pay: ".money($quote['total'])."\nNothing is sold or set aside until this is paid for.";
    }

    /** A wa.me link; WhatsApp wants the country code and digits only: 0803… becomes 234803…. */
    public static function whatsAppUrl(?string $phone, string $message): string
    {
        $to = preg_replace('/\D+/', '', (string) $phone);
        if (strlen($to) === 11 && $to[0] === '0') {
            $to = '234'.substr($to, 1);
        }

        return "https://wa.me/{$to}?text=".rawurlencode($message);
    }

    private function messageLine(mixed $quantity, string $name, int $total): string
    {
        return $this->quantity($quantity).' × '.$name.' — '.money($total);
    }

    private function heading(User $user, \Closure $get): void
    {
        $store = $user->store();
        $this->add('title', $user->business->name);
        foreach ([$store?->address, $store?->phone ?? $user->business->phone, $get('receipt_header')] as $line) {
            if ($line) {
                $this->add('center', $line);
            }
        }
    }

    private function closing(?string $instructions, ?string $footer): void
    {
        foreach (['text' => $instructions, 'center' => $footer] as $kind => $words) {
            if ($words) {
                $this->add('rule');
                $this->add($kind, $words);
            }
        }
    }

    private function item(string $name, mixed $quantity, ?string $bulkUnit, mixed $per, int $price, int $total): void
    {
        $this->add('text', $name);
        $this->add('pair', $this->quantity($quantity).($bulkUnit ? " {$bulkUnit} of {$per}" : '').' × '.money($price), money($total));
    }

    private function quantity(mixed $quantity): string
    {
        return rtrim(rtrim(number_format((float) $quantity, 3, '.', ''), '0'), '.');
    }

    private function add(string $kind, string $left = '', string $right = ''): void
    {
        $this->rows[] = compact('kind', 'left', 'right');
    }

    private function slip(string $title, \Closure $get): array
    {
        return ['title' => $title, 'paper' => (int) $get('receipt_paper_width'), 'rows' => $this->rows];
    }
}
