<?php

namespace App\Http\Controllers;

use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Sale;
use App\Services\Deliveries;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Deliveries — /deliveries (spec Section 14). */
class DeliveryController extends Controller
{
    private const STATES = Delivery::STATUSES + ['cancelled' => 'Cancelled'];

    public function __construct(private Deliveries $deliveries) {}

    public function index(Request $request)
    {
        $filters = collect(['status', 'driver', 'from', 'to', 'q'])->mapWithKeys(fn ($k) => [$k => $request->query($k)])
            ->filter(fn ($v) => is_string($v) && trim($v) !== '')->all();
        $validator = Validator::make($filters, [
            'status' => [Rule::in(array_keys(self::STATES))],
            'driver' => ['regex:/^(none|\d+)$/'],
            'from' => ['date_format:Y-m-d'],
            'to' => ['date_format:Y-m-d'],
            'q' => ['max:100'],
        ]);
        if ($validator->fails()) {
            return redirect()->route('deliveries.index')->withErrors($validator);
        }

        $deliveries = Delivery::with(['sale.invoice', 'customer', 'driver'])
            ->when($filters['status'] ?? null, fn (Builder $q, $s) => $q->inState($s))
            ->when($filters['driver'] ?? null, fn (Builder $q, $d) => $d === 'none' ? $q->whereNull('driver_id') : $q->where('driver_id', $d))
            ->when($filters['from'] ?? null, fn (Builder $q, $d) => $q->whereDate('delivery_date', '>=', $d))
            ->when($filters['to'] ?? null, fn (Builder $q, $d) => $q->whereDate('delivery_date', '<=', $d))
            ->when($filters['q'] ?? null, fn (Builder $q, $term) => $q->whereHas('customer', fn ($c) => $c->search($term)))
            ->orderByDesc('delivery_date')->orderByDesc('id')->paginate(25)->withQueryString();

        return view('deliveries.index', [
            'deliveries' => $deliveries,
            'filters' => $filters,
            'states' => self::STATES,
            'drivers' => Driver::orderBy('name')->get(),
            'counts' => collect(Delivery::STATUSES)->map(fn ($label, $state) => Delivery::inState($state)->count()),
        ]);
    }

    public function create(Request $request)
    {
        // Recent sales that are not on the list yet; the one asked for is always offered.
        $open = Sale::with(['customer', 'invoice.deliveryNote'])->where('status', 'completed')->where('source', '!=', 'import')
            ->whereNotIn('id', Delivery::query()->select('sale_id'));
        $sales = (clone $open)->orderByDesc('id')->limit(200)->get();
        $chosen = $request->integer('sale') ?: (int) old('sale_id');
        if ($chosen && ! $sales->contains('id', $chosen) && ($sale = (clone $open)->find($chosen))) {
            $sales->prepend($sale);
        }

        return view('deliveries.create', [
            'sales' => $sales,
            'chosen' => $chosen,
            'drivers' => Driver::where('is_active', true)->orderBy('name')->get(),
            'today' => $this->deliveries->today($request->user()->business_id),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->details($request) + $request->validate([
            'sale_id' => ['required', 'integer'],
            'driver_id' => ['nullable', 'integer'],
        ], ['sale_id.required' => 'Choose the order to deliver.']);

        $sale = Sale::findOrFail($data['sale_id']);
        $delivery = $this->deliveries->create($request->user(), $sale, $data);

        return redirect()->route('deliveries.show', $delivery)->with('success', 'Delivery saved.');
    }

    public function show(Request $request, Delivery $delivery)
    {
        $delivery->load(['sale.items', 'sale.invoice.deliveryNote', 'customer', 'driver', 'user']);

        return view('deliveries.show', [
            'delivery' => $delivery,
            'history' => $this->deliveries->history($delivery),
        ]);
    }

    public function update(Request $request, Delivery $delivery)
    {
        $this->deliveries->update($request->user(), $delivery, $this->details($request));

        return back()->with('success', 'Delivery saved.');
    }

    public function driver(Request $request, Delivery $delivery)
    {
        $data = $request->validate(['driver_id' => ['nullable', 'integer']]);
        $this->deliveries->assign($request->user(), $delivery, isset($data['driver_id']) ? (int) $data['driver_id'] : null);

        return back()->with('success', $delivery->driver_id ? "Driver: {$delivery->driver->label()}." : 'Driver removed.');
    }

    public function status(Request $request, Delivery $delivery)
    {
        $to = $request->validate(['to' => ['required', Rule::in(['out', 'delivered'])]])['to'];
        $this->deliveries->advance($request->user(), $delivery, $to);

        return back()->with('success', 'Marked '.strtolower(Delivery::STATUSES[$to]).'.');
    }

    private function details(Request $request): array
    {
        return $request->validate([
            'delivery_date' => ['required', 'date_format:Y-m-d'],
            'address' => ['nullable', 'string', 'max:500'],
            'note' => ['nullable', 'string', 'max:500'],
        ]) + ['address' => null, 'note' => null];
    }
}
