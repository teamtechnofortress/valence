<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Driver;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Service;
use App\Services\Checkout;
use App\Services\DocumentPdf;
use App\Services\InvoiceAccounts;
use App\Services\Invoicing;
use App\Services\Settings;
use App\Services\WholesaleDiscount;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Invoices — /invoices (spec Section 8). */
class InvoiceController extends Controller
{
    private const TABS = ['all' => 'All', 'pending' => 'Unpaid', 'overdue' => 'Overdue', 'paid' => 'Paid'];

    public function __construct(protected Invoicing $invoicing, protected Checkout $checkout, protected Settings $settings) {}

    public function index(Request $request)
    {
        $tab = array_key_exists((string) $request->query('tab'), self::TABS) ? $request->query('tab') : 'all';
        $filters = collect(['from', 'to', 'min', 'max'])->mapWithKeys(fn ($k) => [$k => $request->query($k)])
            ->filter(fn ($v) => is_string($v) && trim($v) !== '')->all();
        $validator = Validator::make($filters, [
            'from' => ['date_format:Y-m-d'],
            'to' => ['date_format:Y-m-d'],
            'min' => ['regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'max' => ['regex:/^\d{1,12}(\.\d{1,2})?$/'],
        ]);
        if ($validator->fails()) {
            return redirect()->route('invoices.index')->withErrors($validator);
        }
        $today = $this->invoicing->today($request->user()->business_id);
        $search = is_string($request->query('q')) ? trim($request->query('q')) : '';
        $invoices = $this->matching($tab, $search, $filters, $today)
            ->orderByDesc('id')->paginate(25)->withQueryString();

        return view('invoices.index', [
            'invoices' => $invoices,
            'tab' => $tab,
            'tabs' => self::TABS,
            'filters' => $filters,
            'search' => $search,
            'today' => $today,
            'stats' => $this->stats($today),
        ]);
    }

    public function create(Request $request)
    {
        $today = $this->invoicing->today($request->user()->business_id);

        // The client's customers pay when the drinks arrive, so an invoice falls due the same day unless changed.
        $invoice = new Invoice(['order_channel' => 'Phone', 'due_date' => $today]);

        return view('invoices.form', $this->formData($request, $invoice, $today));
    }

    public function store(Request $request)
    {
        $invoice = $this->invoicing->create($request->user(), $this->input($request));

        return redirect()->route('invoices.show', $invoice)->with('success', "Invoice {$invoice->number} created. Nothing leaves stock until it is marked as paid.");
    }

    public function show(Request $request, Invoice $invoice)
    {
        return view('invoices.show', $this->document($request, $invoice) + [
            'methods' => $this->invoicing->paymentMethods($request->user()->business_id),
        ]);
    }

    public function print(Request $request, Invoice $invoice)
    {
        $pdf = $request->boolean('pdf');
        $page = view('invoices.print', $this->document($request, $invoice) + ['pdf' => $pdf]);

        return $pdf ? app(DocumentPdf::class)->response(app(DocumentPdf::class)->a4($page->render()), 'Invoice '.$invoice->number.'.pdf') : $page;
    }

    public function edit(Request $request, Invoice $invoice)
    {
        if (! $invoice->isAwaitingPayment() && ! $invoice->isLive()) {
            return redirect()->route('invoices.show', $invoice)->with('error', 'This invoice is closed and can no longer be edited.');
        }

        return view('invoices.form', $this->formData($request, $invoice, $this->invoicing->today($request->user()->business_id)));
    }

    public function update(Request $request, Invoice $invoice)
    {
        $this->invoicing->update($request->user(), $invoice, $this->input($request, $invoice));

        return redirect()->route('invoices.show', $invoice)->with('success', 'Saved.');
    }

    public function paid(Request $request, Invoice $invoice)
    {
        $v = $request->validate([
            'method' => ['required', 'string', 'max:60'],
            'type' => ['nullable', 'in:full,part'],
            'amount' => ['nullable', 'string', 'max:20'],
        ], ['method.required' => 'Choose how the customer paid.']);
        $invoice = $this->invoicing->markPaid($request->user(), $invoice, $v);
        $note = $invoice->deliveryNote()->first();

        $owed = $invoice->sale->credit?->outstanding() ?? 0;
        $done = $owed > 0 ? 'part paid, '.money($owed).' owing' : 'marked as paid';

        return redirect()->route('invoices.show', $invoice)->with('success', "{$invoice->number} {$done}. The drinks have left stock".($note ? " and delivery note {$note->number} was raised." : '.'));
    }

    public function cancel(Request $request, Invoice $invoice)
    {
        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => 'Tick the box to confirm the cancellation.']);
        $this->invoicing->cancel($request->user(), $invoice);

        return redirect()->route('invoices.show', $invoice)->with('success', "{$invoice->number} cancelled. The drinks are back in stock and nothing is owed.");
    }

    public function destroy(Request $request, Invoice $invoice)
    {
        $this->invoicing->delete($request->user(), $invoice);

        return redirect()->route('invoices.index')->with('success', "{$invoice->number} deleted.");
    }

    // ---- helpers ---------------------------------------------------------------

    /** The list the website and the phone both show: a status tab, a search and the date and amount filters. */
    protected function matching(string $tab, string $search, array $filters, string $today): Builder
    {
        $like = '%'.addcslashes($search, '%_\\').'%';

        return Invoice::with(['customer', 'sale.credit', 'deliveryNote'])
            ->when($tab !== 'all', fn (Builder $q) => $q->inState($tab, $today))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('number', 'like', $like)
                ->orWhere('buyer_name', 'like', $like)->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like))))
            ->when($filters['from'] ?? null, fn (Builder $q, $d) => $q->whereDate('invoice_date', '>=', $d))
            ->when($filters['to'] ?? null, fn (Builder $q, $d) => $q->whereDate('invoice_date', '<=', $d))
            ->when($filters['min'] ?? null, fn (Builder $q, $v) => $q->where(fn (Builder $q) => $q->whereHas('sale', fn ($s) => $s->where('total', '>=', Money::parse($v)))->orWhere(fn (Builder $q) => $q->whereNull('sale_id')->where('quoted_total', '>=', Money::parse($v)))))
            ->when($filters['max'] ?? null, fn (Builder $q, $v) => $q->where(fn (Builder $q) => $q->whereHas('sale', fn ($s) => $s->where('total', '<=', Money::parse($v)))->orWhere(fn (Builder $q) => $q->whereNull('sale_id')->where('quoted_total', '<=', Money::parse($v)))));
    }

    /** The four figures above the list. */
    protected function stats(string $today): array
    {
        $value = fn (?string $state) => (int) DB::table('sales')
            ->whereIn('id', Invoice::query()->when($state, fn (Builder $q) => $q->inState($state, $today))->whereNotNull('sale_id')->select('sale_id'))
            ->where('status', 'completed')->sum(DB::raw('total - returned_total'));

        return [
            'count' => Invoice::count(),
            'value' => $value('paid'),
            'pending' => Invoice::inState('pending', $today)->count(),
            'overdue' => Invoice::inState('overdue', $today)->count(),
            'paid' => Invoice::inState('paid', $today)->count(),
            // Asked for and not yet received: new invoices in full, older credit ones by what is left.
            'outstanding' => (int) Invoice::whereNull('sale_id')->sum('quoted_total')
                + (int) Invoice::with('sale.credit')->whereHas('sale', fn ($s) => $s->where('status', 'completed'))->get()
                    ->sum(fn (Invoice $i) => $i->sale->credit?->outstanding() ?? 0),
        ];
    }

    /** Everything the detail page and the printed invoice show. */
    protected function document(Request $request, Invoice $invoice): array
    {
        $user = $request->user();
        $invoice->load(['customer', 'user', 'store', 'deliveryNote', 'sale.delivery.driver', 'sale.items', 'sale.credit.payments', 'sale.payments', 'sale.returns']);

        $problem = null;
        if ($invoice->isAwaitingPayment()) {
            try {
                $quote = $invoice->quote ?? $this->checkout->quote($user, $invoice->draft_items, $invoice->discount_percent, $invoice->customer_id);
            } catch (ValidationException $e) {
                $quote = null;
                $problem = collect($e->errors())->flatten()->first();
            }
        }
        $sale = $invoice->sale;
        $source = $sale ? $sale->only('subtotal', 'discount', 'tax', 'total', 'tax_name', 'tax_rate', 'tax_mode') : ($quote ?? null);

        return [
            'invoice' => $invoice,
            'today' => $this->invoicing->today($user->business_id),
            'lines' => collect($sale ? $sale->items->toArray() : ($quote['lines'] ?? [])),
            'sums' => $source,
            'problem' => $problem,
            'owed' => $sale?->credit?->outstanding() ?? 0,
            'business' => $user->business,
            'taxId' => $this->settings->get($user->business_id, 'tax_id'),
            'instructions' => $this->settings->get($user->business_id, 'payment_instructions'),
            'accounts' => app(InvoiceAccounts::class)->forInvoice($user->business_id, $invoice->pay_to),
        ];
    }

    /** Every thing that can go on a line, keyed "type:id:variant:bulk". */
    protected function choices(Request $request): array
    {
        $bulk = (bool) $this->settings->get($request->user()->business_id, 'bulk_sale');
        $choices = [];
        foreach (Product::with(['variants', 'bulkPrices'])->where('status', 'active')->orderBy('name')->get() as $p) {
            foreach ($p->has_variants ? $p->variants : [null] as $v) {
                $name = $p->name.($v ? ' ('.$v->label().')' : '');
                $choices["product:{$p->id}:".($v?->id).':'] = ['label' => "{$name} — {$p->unit}", 'price' => $v?->selling_price ?? $p->selling_price];
                foreach ($bulk && $p->allow_bulk_sale ? $p->bulkPrices : [] as $tier) {
                    $choices["product:{$p->id}:".($v?->id).":{$tier->id}"] = ['label' => "{$name} — {$tier->bulk_unit} of {$tier->units_per_bulk}", 'price' => $tier->price];
                }
            }
        }
        foreach (Service::where('status', 'active')->orderBy('name')->get() as $s) {
            $choices["service:{$s->id}::"] = ['label' => "{$s->name} — service", 'price' => $s->price];
        }

        return $choices;
    }

    private function formData(Request $request, Invoice $invoice, string $today): array
    {
        $rows = collect($invoice->draft_items)->map(fn ($i) => [
            'what' => implode(':', [$i['type'], $i['id'], $i['variant_id'] ?? '', $i['bulk_id'] ?? '']),
            'qty' => $i['qty'],
        ])->all();

        return [
            'invoice' => $invoice,
            'today' => $today,
            'customers' => Customer::orderBy('name')->get(['id', 'name', 'phone', 'type', 'status', 'address']),
            'choices' => $this->choices($request),
            'rows' => old('items', $rows ?: [['what' => '', 'qty' => '']]),
            'drivers' => $request->user()->hasPermission('deliveries.manage') ? Driver::where('is_active', true)->orderBy('name')->get() : collect(),
            'channels' => config('wholesale.order_channels'),
            'accounts' => app(InvoiceAccounts::class)->filled($request->user()->business_id),
            'steps' => app(WholesaleDiscount::class)->get($request->user()->business_id)['tiers'],
            'tax' => $this->checkout->taxFor($request->user()->business_id),
            'token' => (string) Str::uuid(),
        ];
    }

    protected function input(Request $request, ?Invoice $editing = null): array
    {
        $full = ! $editing || $editing->isAwaitingPayment(); // a paid or sent-out invoice only takes channel, due date, account and notes

        $v = $request->validate([
            'order_channel' => ['required', Rule::in(config('wholesale.order_channels'))],
            'due_date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'pay_to' => ['nullable', Rule::in(config('wholesale.invoice_accounts'))],
        ] + ($full ? [
            'token' => [$editing ? 'nullable' : 'required', 'string', 'max:40'],
            'customer_id' => ['required', 'regex:/^(\d+|new)$/'],
            'buyer_name' => ['nullable', 'required_if:customer_id,new', 'string', 'max:120'],
            'buyer_phone' => ['nullable', 'string', 'max:40'],
            'buyer_address' => ['nullable', 'string', 'max:500'],
            'delivery_address' => ['nullable', 'string', 'max:500'],
            'terms' => ['nullable', 'string', 'max:500'],
            'driver_id' => ['nullable', 'integer'],
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'items' => ['required', 'array', 'max:200'],
            'items.*.what' => ['nullable', 'regex:/^(product|service):\d+:\d*:\d*$/'],
            'items.*.qty' => ['nullable'],
        ] : []), ['customer_id.required' => 'Choose the customer.', 'buyer_name.required_if' => 'Enter the new customer\'s name.']);

        if ($full) {
            $items = [];
            foreach ($v['items'] as $row) {
                if (empty($row['what'])) {
                    continue; // an unused line
                }
                [$type, $id, $variant, $tier] = explode(':', $row['what']);
                $items[] = ['type' => $type, 'id' => (int) $id, 'variant_id' => $variant ?: null, 'bulk_id' => $tier ?: null, 'qty' => (string) ($row['qty'] ?? '')];
            }
            if (! $items) {
                throw ValidationException::withMessages(['items' => 'Add at least one item.']);
            }
            $v['items'] = $items;
            if ($v['customer_id'] === 'new') {
                $v['customer_id'] = null; // a one-time customer, kept only on the invoice
            }
        }

        return $v + ['notes' => null, 'delivery_address' => null, 'terms' => null, 'token' => ''];
    }
}
