<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\InvoiceController as WebInvoiceController;
use App\Models\Customer;
use App\Models\Invoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Invoices on the phone: the website's list, document and payment rules, laid out as JSON. */
class InvoiceController extends WebInvoiceController
{
    public function list(Request $request): JsonResponse
    {
        $today = $this->invoicing->today($request->user()->business_id);
        $tab = in_array($request->query('tab'), ['pending', 'overdue', 'paid'], true) ? $request->query('tab') : 'all';
        $invoices = $this->matching($tab, trim($request->string('q')->value()), [], $today)->orderByDesc('id')->paginate(25);
        $stats = $this->stats($today);

        return response()->json([
            'data' => collect($invoices->items())->map(fn (Invoice $invoice) => $this->row($invoice, $today)),
            'meta' => ['current_page' => $invoices->currentPage(), 'last_page' => $invoices->lastPage()],
            'stats' => [
                'count' => (string) $stats['count'],
                'open' => (string) ($stats['pending'] + $stats['overdue']),
                'outstanding' => money($stats['outstanding']),
                'paid' => money($stats['value']),
            ],
        ]);
    }

    public function detail(Request $request, Invoice $invoice): JsonResponse
    {
        $page = $this->document($request, $invoice);
        $user = $request->user();
        $sale = $invoice->sale;
        $sums = $page['sums'];

        return response()->json($this->row($invoice, $page['today']) + [
            'phone' => $invoice->buyerPhone(),
            'created_by' => $invoice->user->name,
            'notes' => $invoice->notes,
            'deliver_to' => $invoice->deliveryNote?->delivery_address ?? $invoice->delivery_address,
            'delivery_note' => $invoice->deliveryNote?->number,
            'sale' => $sale?->number,
            'problem' => $page['problem'],
            'lines' => $page['lines']->map(fn ($line) => [
                'name' => $line['name'].($line['bulk_unit'] ? " ({$line['bulk_unit']})" : ''),
                'quantity' => (string) (float) $line['quantity'],
                'price' => money($line['unit_price']),
                'amount' => money($line['line_total']),
            ])->values(),
            'sums' => $sums ? array_values(array_filter([
                ['label' => 'Subtotal', 'value' => money($sums['subtotal'])],
                $sums['discount'] ? ['label' => 'Discount', 'value' => '-'.money($sums['discount'])] : null,
                $sums['tax'] ? ['label' => $sums['tax_name'], 'value' => money($sums['tax'])] : null,
                ['label' => 'Total', 'value' => money($sums['total'])],
                $sale ? ['label' => 'Balance due', 'value' => money($page['owed'])] : null,
            ])) : [],
            'accounts' => collect($page['accounts'])->map(fn ($account) => "{$account['bank']} · {$account['number']} · {$account['name']}")->values(),
            'can_pay' => $invoice->isAwaitingPayment() && ! $page['problem'] && $sums && $user->hasPermission('invoices.create'),
            'total_kobo' => $sums['total'] ?? 0,
            'methods' => $this->invoicing->paymentMethods($user->business_id),
        ]);
    }

    /** What the new invoice form needs. */
    public function options(Request $request): JsonResponse
    {
        return response()->json([
            'customers' => Customer::where('status', '!=', 'blocked')->orderBy('name')->get(['id', 'name', 'type']),
            'items' => collect($this->choices($request))->map(fn (array $choice, string $what) => [
                'what' => $what, 'label' => $choice['label'], 'price' => money($choice['price']),
            ])->values(),
            'channels' => config('wholesale.order_channels'),
            'today' => $this->invoicing->today($request->user()->business_id),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function add(Request $request): JsonResponse
    {
        $invoice = $this->invoicing->create($request->user(), $this->input($request));

        return response()->json(['id' => $invoice->id, 'number' => $invoice->number], 201);
    }

    public function pay(Request $request, Invoice $invoice): JsonResponse
    {
        $this->paid($request, $invoice);

        return response()->json(['id' => $invoice->id]);
    }

    public function pdf(Request $request, Invoice $invoice)
    {
        return $this->print($request->merge(['pdf' => true]), $invoice);
    }

    /** @return array<string, mixed> */
    private function row(Invoice $invoice, string $today): array
    {
        $total = $invoice->sale ? $invoice->sale->netTotal() : $invoice->quoted_total;

        return [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'customer' => $invoice->buyerName(),
            'channel' => $invoice->order_channel,
            'total' => $total === null ? '—' : money($total),
            'state' => $invoice->state($today)[1],
            'date' => fmt_date($invoice->invoice_date->toDateString().' 12:00'),
            'due' => fmt_date($invoice->due_date->toDateString().' 12:00'),
        ];
    }
}
