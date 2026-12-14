<?php

namespace App\Http\Controllers;

use App\Models\BulkPrice;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Services\AuthorizationCodes;
use App\Services\DocumentPdf;
use App\Services\PurchaseOrders;
use App\Services\Purchases;
use App\Services\Settings;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Purchase orders — /purchase-orders (spec Section 10). */
class PurchaseOrderController extends Controller
{
    public function __construct(private PurchaseOrders $orders, private Purchases $purchases, private Settings $settings, private AuthorizationCodes $codes) {}

    public function index(Request $request)
    {
        $status = $request->query('status');
        $status = is_string($status) && isset(PurchaseOrder::STATUSES[$status]) ? $status : null;
        $counts = PurchaseOrder::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return view('purchase-orders.index', [
            'orders' => PurchaseOrder::with('supplier')->when($status, fn ($q) => $q->where('status', $status))
                ->orderByDesc('id')->paginate(25)->withQueryString(),
            'status' => $status,
            'counts' => $counts,
        ]);
    }

    public function create(Request $request)
    {
        return view('purchase-orders.create', $this->form($request, $this->purchases->choices($request->user()->business_id)) + [
            'order' => null,
            'rows' => array_values((array) old('items', [['what' => '', 'qty' => '', 'cost' => '']])),
            'supplierId' => (int) old('supplier_id', $request->integer('supplier')),
        ]);
    }

    public function store(Request $request)
    {
        $v = $this->input($request, [
            'token' => ['required', 'string', 'max:40'],
            'order_to' => ['required', Rule::in(array_keys(PurchaseOrder::ORDER_TO))],
        ]);
        $order = $this->orders->create($request->user(), $v);

        return redirect()->route('purchase-orders.show', $order)->with('success', "{$order->number} saved. No stock has been added.");
    }

    public function edit(Request $request, PurchaseOrder $order)
    {
        if (! $order->canBeReceived()) {
            return redirect()->route('purchase-orders.show', $order)->with('error', "{$order->number} can no longer be edited.");
        }
        $bid = $request->user()->business_id;
        $choices = $this->purchases->choices($bid);

        // Each saved line has to be something that can still be picked, or saving would drop it.
        $rows = [];
        foreach ($order->items()->orderBy('id')->get() as $item) {
            $tier = $item->units_per_bulk > 1 ? BulkPrice::where('product_id', $item->product_id)
                ->where('bulk_unit', $item->unit)->where('units_per_bulk', $item->units_per_bulk)->value('id') : null;
            $what = "{$item->product_id}:{$item->product_variant_id}:{$tier}";
            if (($item->units_per_bulk > 1 && ! $tier) || ! isset($choices[$what])) {
                return redirect()->route('purchase-orders.show', $order)
                    ->with('error', "{$item->name} is no longer sold that way, so this order cannot be edited. Cancel it and make a new one.");
            }
            $rows[] = ['what' => $what, 'qty' => (string) (float) $item->quantity, 'cost' => Money::toInput($item->unit_cost)];
        }

        return view('purchase-orders.create', $this->form($request, $choices) + [
            'order' => $order,
            'rows' => array_values((array) old('items', $rows)),
            'supplierId' => (int) old('supplier_id', $order->supplier_id),
        ]);
    }

    public function update(Request $request, PurchaseOrder $order)
    {
        $v = $this->input($request);
        $this->orders->update($request->user(), $order, $v);

        return redirect()->route('purchase-orders.show', $order)->with('success', "{$order->number} saved.");
    }

    public function show(Request $request, PurchaseOrder $order)
    {
        return view('purchase-orders.show', $this->document($request, $order));
    }

    public function print(Request $request, PurchaseOrder $order)
    {
        $pdf = $request->boolean('pdf');
        $page = view('purchase-orders.print', $this->document($request, $order) + ['pdf' => $pdf]);

        return $pdf ? app(DocumentPdf::class)->response(app(DocumentPdf::class)->a4($page->render()), 'Purchase order '.$order->number.'.pdf') : $page;
    }

    public function status(Request $request, PurchaseOrder $order)
    {
        $v = $request->validate(['status' => ['required', Rule::in(array_keys(PurchaseOrder::STATUSES))]]);
        $this->orders->move($request->user(), $order, $v['status']);

        return redirect()->route('purchase-orders.show', $order)->with('success', "{$order->number} marked ".PurchaseOrder::STATUSES[$v['status']].'.');
    }

    public function receiveForm(Request $request, PurchaseOrder $order)
    {
        if (! $order->canBeReceived()) {
            return redirect()->route('purchase-orders.show', $order);
        }
        $bid = $request->user()->business_id;

        return view('purchase-orders.receive', [
            'order' => $order->load(['supplier', 'items']),
            'today' => $this->purchases->today($bid),
            'trackExpiry' => (bool) $this->settings->get($bid, 'track_expiry'),
            'trackBatches' => (bool) $this->settings->get($bid, 'track_batches'),
            'requireExpiry' => (bool) $this->settings->get($bid, 'require_expiry'),
            'needsCode' => $this->codes->required($request->user(), 'purchase'),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function receive(Request $request, PurchaseOrder $order)
    {
        $v = $request->validate([
            'token' => ['required', 'string', 'max:40'],
            'qty' => ['required', 'array'],
            'qty.*' => ['nullable', 'string', 'max:20'],
            'cost' => ['required', 'array'],
            'cost.*' => ['nullable', 'string', 'max:20'],
            'batch_no' => ['nullable', 'array'],
            'batch_no.*' => ['nullable', 'string', 'max:60'],
            'expiry_date' => ['nullable', 'array'],
            'expiry_date.*' => ['nullable', 'date_format:Y-m-d'],
            'invoice_no' => ['nullable', 'string', 'max:100'],
            'purchase_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'auth_code' => ['nullable', 'string', 'max:10'],
        ]) + ['batch_no' => [], 'expiry_date' => [], 'invoice_no' => null, 'due_date' => null, 'notes' => null, 'auth_code' => null];
        $purchase = $this->orders->receive($request->user(), $order, $v);
        $to = $request->user()->hasPermission('purchases.view')
            ? route('purchases.show', $purchase) : route('purchase-orders.show', $order);

        return redirect($to)->with('success', ($order->fresh()->status === 'partial' ? "Part of {$order->number}" : $order->number)." received as {$purchase->number}. The stock has been added.");
    }

    public function sendCode(Request $request)
    {
        $this->codes->issue($request->user(), 'purchase');

        return back()->withInput()->with('success', 'Code emailed. It works for 15 minutes.');
    }

    private function form(Request $request, array $choices): array
    {
        return [
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            'choices' => $choices,
            'today' => $this->purchases->today($request->user()->business_id),
            'store' => $request->user()->store(),
            'token' => (string) Str::uuid(),
        ];
    }

    private function input(Request $request, array $more = []): array
    {
        $v = $request->validate($more + [
            'supplier_id' => ['nullable', 'integer'],
            'expected_date' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'tax_rate' => ['nullable', 'regex:/^\d{1,3}(\.\d{1,3})?$/'],
            'items' => ['required', 'array', 'max:200'],
            'items.*.what' => ['nullable', 'regex:/^\d+:\d*:\d*$/'],
            'items.*.qty' => ['nullable', 'string', 'max:20'],
            'items.*.cost' => ['nullable', 'string', 'max:20'],
        ]) + ['supplier_id' => null, 'expected_date' => null, 'notes' => null, 'tax_rate' => null];
        $v['items'] = $this->purchases->rows($v['items']);

        return $v;
    }

    private function document(Request $request, PurchaseOrder $order): array
    {
        $order->load(['supplier', 'user', 'store', 'items', 'purchases']);

        return ['order' => $order, 'business' => $request->user()->business];
    }
}
