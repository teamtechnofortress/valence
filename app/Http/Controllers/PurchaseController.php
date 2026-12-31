<?php

namespace App\Http\Controllers;

use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\Supplier;
use App\Services\AuthorizationCodes;
use App\Services\Checkout;
use App\Services\DocumentPdf;
use App\Services\PurchaseDeletion;
use App\Services\Purchases;
use App\Services\Settings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Purchases — /purchases (spec Section 10). */
class PurchaseController extends Controller
{
    public function __construct(private Purchases $purchases, private Checkout $checkout, private Settings $settings, private AuthorizationCodes $codes) {}

    public function index(Request $request)
    {
        $filters = collect(['q', 'status', 'supplier', 'from', 'to'])->mapWithKeys(fn ($k) => [$k => $request->query($k)])
            ->filter(fn ($v) => is_string($v) && trim($v) !== '')->all();
        $validator = Validator::make($filters, [
            'q' => ['max:100'],
            'status' => [Rule::in(array_keys(Purchase::STATUSES))],
            'supplier' => ['integer'],
            'from' => ['date_format:Y-m-d'],
            'to' => ['date_format:Y-m-d'],
        ]);
        if ($validator->fails()) {
            return redirect()->route('purchases.index')->withErrors($validator);
        }

        // The cards add up whatever the filters show.
        $query = Purchase::query()
            ->when($filters['q'] ?? null, fn (Builder $q, $term) => $q->where(fn ($w) => $w->where('number', 'like', "%{$term}%")->orWhere('invoice_no', 'like', "%{$term}%")))
            ->when($filters['status'] ?? null, fn (Builder $q, $s) => $q->withPaymentStatus($s))
            ->when($filters['supplier'] ?? null, fn (Builder $q, $id) => $q->where('supplier_id', $id))
            ->when($filters['from'] ?? null, fn (Builder $q, $d) => $q->whereDate('purchase_date', '>=', $d))
            ->when($filters['to'] ?? null, fn (Builder $q, $d) => $q->whereDate('purchase_date', '<=', $d));
        $left = Purchase::BALANCE_SQL;

        return view('purchases.index', [
            'purchases' => (clone $query)->with('supplier')->orderByDesc('purchase_date')->orderByDesc('id')->paginate(25)->withQueryString(),
            'filters' => $filters,
            'suppliers' => Supplier::withTrashed()->orderBy('name')->get(['id', 'name']),
            'stats' => [
                'count' => (clone $query)->count(),
                'value' => (int) (clone $query)->sum(DB::raw('total - returned_total')),
                'paid' => (int) (clone $query)->sum('amount_paid'),
                'due' => (int) (clone $query)->whereRaw("{$left} > 0")->sum(DB::raw($left)),
                'theyOwe' => -(int) (clone $query)->whereRaw("{$left} < 0")->sum(DB::raw($left)),
            ],
        ]);
    }

    public function create(Request $request)
    {
        $bid = $request->user()->business_id;
        $today = $this->purchases->today($bid);

        return view('purchases.create', [
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            'supplierId' => (int) old('supplier_id', $request->integer('supplier')),
            'choices' => $this->purchases->choices($bid),
            'rows' => array_values((array) old('items', [['what' => '', 'qty' => '', 'cost' => '']])),
            'today' => $today,
            'tenders' => $this->checkout->payOutMethods($bid),
            'trackExpiry' => (bool) $this->settings->get($bid, 'track_expiry'),
            'trackBatches' => (bool) $this->settings->get($bid, 'track_batches'),
            'requireExpiry' => (bool) $this->settings->get($bid, 'require_expiry'),
            'hasTill' => (bool) $this->settings->get($bid, 'cash_register'),
            'needsCode' => $this->codes->required($request->user(), 'purchase'),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request)
    {
        $purchase = $this->recordFrom($request);

        return redirect()->route('purchases.show', $purchase)->with('success', "{$purchase->number} recorded. The stock has been added.");
    }

    protected function recordFrom(Request $request): Purchase
    {
        $v = $request->validate([
            'token' => ['required', 'string', 'max:40'],
            'supplier_id' => ['required', 'integer'],
            'invoice_no' => ['nullable', 'string', 'max:100'],
            'purchase_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'tax_rate' => ['nullable', 'regex:/^\d{1,3}(\.\d{1,3})?$/'],
            'payment' => ['required', 'in:full,partial,none,paid'],
            'amount' => ['nullable', 'string', 'max:20'],
            'method' => ['nullable', 'string', 'max:60'],
            'reference' => ['nullable', 'string', 'max:100'],
            'auth_code' => ['nullable', 'string', 'max:10'],
            'from_till' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'max:200'],
            'items.*.what' => ['nullable', 'regex:/^\d+:\d*:\d*$/'],
            'items.*.qty' => ['nullable', 'string', 'max:20'],
            'items.*.cost' => ['nullable', 'string', 'max:20'],
            'items.*.excise' => ['nullable', 'string', 'max:20'],
            'items.*.received' => ['nullable', 'string', 'max:20'],
            'items.*.promo' => ['nullable', 'string', 'max:20'],
            'items.*.batch_no' => ['nullable', 'string', 'max:60'],
            'items.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
        ] + PurchaseFileController::rules(), ['supplier_id.required' => 'Choose the supplier.', 'payment.required' => 'Say whether it is paid.'] + PurchaseFileController::messages());
        unset($v['invoice_files']);

        $items = $this->purchases->rows($v['items']);

        $purchase = $this->purchases->record($request->user(), ['items' => $items] + $v + [
            'invoice_no' => null, 'due_date' => null, 'notes' => null, 'tax_rate' => null,
            'amount' => null, 'method' => null, 'reference' => null, 'auth_code' => null,
        ]);

        // The same form sent twice is the same purchase, so its photos are not added twice.
        if ($purchase->wasRecentlyCreated) {
            PurchaseFileController::attach($request, $purchase, $request->file('invoice_files', []));
        }

        return $purchase;
    }

    public function show(Request $request, Purchase $purchase)
    {
        return view('purchases.show', $this->document($request, $purchase) + [
            'tenders' => $this->checkout->payOutMethods($request->user()->business_id),
            'hasTill' => (bool) $this->settings->get($request->user()->business_id, 'cash_register'),
            'needsCode' => $this->codes->required($request->user(), 'purchase'),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function destroy(Request $request, Purchase $purchase, PurchaseDeletion $deletion)
    {
        $deletion->delete($request->user(), $purchase);

        return redirect()->route('purchases.index')->with('success', "{$purchase->number} deleted.");
    }

    public function print(Request $request, Purchase $purchase)
    {
        $pdf = $request->boolean('pdf');
        $page = view('purchases.print', $this->document($request, $purchase) + ['pdf' => $pdf]);

        return $pdf ? app(DocumentPdf::class)->response(app(DocumentPdf::class)->a4($page->render()), 'Purchase '.$purchase->number.'.pdf') : $page;
    }

    public function edit(Purchase $purchase)
    {
        return view('purchases.edit', ['purchase' => $purchase->load('supplier')]);
    }

    public function update(Request $request, Purchase $purchase)
    {
        $v = $request->validate([
            'invoice_no' => ['nullable', 'string', 'max:100'],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]) + ['invoice_no' => null, 'due_date' => null, 'notes' => null];
        $this->purchases->update($request->user(), $purchase, $v);

        return redirect()->route('purchases.show', $purchase)->with('success', 'Saved.');
    }

    public function pay(Request $request, Purchase $purchase)
    {
        $v = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'amount' => ['required', 'string', 'max:20'],
            'method' => ['required', 'string', 'max:60'],
            'reference' => ['nullable', 'string', 'max:100'],
            'auth_code' => ['nullable', 'string', 'max:10'],
            'from_till' => ['nullable', 'boolean'],
        ]) + ['reference' => null, 'auth_code' => null];
        $this->purchases->pay($request->user(), $purchase, $v);

        $purchase->refresh();
        $left = $purchase->balance();

        return redirect()->route('purchases.show', $purchase)->with('success', match (true) {
            $left === 0 => 'Payment recorded — this purchase is settled.',
            $left > 0 => 'Payment recorded. '.money($left).' still owed to the supplier.',
            default => 'Recorded. The supplier still owes you '.money(-$left).'.',
        });
    }

    public function returnForm(Request $request, Purchase $purchase)
    {
        return view('purchases.return', [
            'purchase' => $purchase->load(['supplier', 'items']),
            'reasons' => PurchaseReturn::REASONS,
            'needsCode' => $this->codes->required($request->user(), 'purchase'),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function storeReturn(Request $request, Purchase $purchase)
    {
        $v = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'reason' => ['required', Rule::in(array_keys(PurchaseReturn::REASONS))],
            'note' => ['nullable', 'string', 'max:500'],
            'qty' => ['required', 'array'],
            'auth_code' => ['nullable', 'string', 'max:10'],
            'confirm' => ['accepted'],
        ], ['confirm.accepted' => 'Tick the box to confirm the goods are leaving the shop.']) + ['note' => null, 'auth_code' => null];
        $return = $this->purchases->giveBack($request->user(), $purchase, $v);

        return redirect()->route('purchases.show', $purchase)->with('success', "{$return->number} recorded. Goods worth ".money($return->value).' have left stock.');
    }

    public function sendCode(Request $request)
    {
        $this->codes->issue($request->user(), 'purchase');

        return back()->withInput()->with('success', 'Code emailed. It works for 15 minutes.');
    }

    private function document(Request $request, Purchase $purchase): array
    {
        $purchase->load(['supplier', 'order', 'user', 'store', 'items', 'payments.user', 'returns.items.item', 'returns.user']);

        return ['purchase' => $purchase, 'business' => $request->user()->business];
    }
}
