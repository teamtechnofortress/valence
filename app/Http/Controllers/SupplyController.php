<?php

namespace App\Http\Controllers;

use App\Models\PurchaseOrder;
use App\Models\Supply;
use App\Services\Settings;
use App\Services\Supplies;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Incoming Supply — /supplies/incoming (spec Section 10). */
class SupplyController extends Controller
{
    public function __construct(private Supplies $supplies) {}

    public function index(Request $request)
    {
        $status = $request->query('status');
        $status = is_string($status) && isset(Supply::STATUSES[$status]) ? $status : null;

        return view('supplies.index', [
            'supplies' => Supply::with('order')->when($status, fn ($q) => $q->where('status', $status))
                ->orderByDesc('id')->paginate(25)->withQueryString(),
            'status' => $status,
            'counts' => Supply::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
        ]);
    }

    public function show(Supply $supply)
    {
        return view('supplies.show', ['supply' => $supply->load(['items', 'order', 'store', 'user', 'decider'])]);
    }

    public function create(Request $request, PurchaseOrder $order, Settings $settings)
    {
        if (! $order->canBeSupplied()) {
            return redirect()->route('purchase-orders.show', $order);
        }
        $bid = $request->user()->business_id;

        return view('supplies.create', [
            'order' => $order->load(['items', 'store']),
            'today' => now($settings->get($bid, 'timezone'))->toDateString(),
            'trackExpiry' => (bool) $settings->get($bid, 'track_expiry'),
            'trackBatches' => (bool) $settings->get($bid, 'track_batches'),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request, PurchaseOrder $order)
    {
        $v = $request->validate([
            'token' => ['required', 'string', 'max:40'],
            'sent_date' => ['required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:1000'],
            'qty' => ['required', 'array'],
            'qty.*' => ['nullable', 'string', 'max:20'],
            'batch_no' => ['nullable', 'array'],
            'batch_no.*' => ['nullable', 'string', 'max:60'],
            'expiry_date' => ['nullable', 'array'],
            'expiry_date.*' => ['nullable', 'date_format:Y-m-d'],
        ]) + ['note' => null, 'batch_no' => [], 'expiry_date' => []];
        $supply = $this->supplies->send($request->user(), $order, $v);

        return redirect()->route('supplies.show', $supply)->with('success', "{$supply->number} sent. No stock is added until it is accepted.");
    }

    public function accept(Request $request, Supply $supply)
    {
        $this->supplies->accept($request->user(), $supply);

        return redirect()->route('supplies.show', $supply)->with('success', "{$supply->number} accepted. The stock has been added.");
    }

    public function reject(Request $request, Supply $supply)
    {
        $v = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $this->supplies->reject($request->user(), $supply, $v['reason']);

        return redirect()->route('supplies.show', $supply)->with('success', "{$supply->number} rejected. No stock was added.");
    }
}
