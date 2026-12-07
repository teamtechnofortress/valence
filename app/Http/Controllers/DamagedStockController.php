<?php

namespace App\Http\Controllers;

use App\Models\CrateEntry;
use App\Models\DamagedStock;
use App\Models\Supplier;
use App\Services\Damages;
use App\Services\Purchases;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Damaged Stock — /damaged-stock (spec Section 9). */
class DamagedStockController extends Controller
{
    public function __construct(private Damages $damages, private Purchases $purchases) {}

    public function index(Request $request)
    {
        $filters = collect(['q', 'from', 'to', 'sent'])->mapWithKeys(fn ($k) => [$k => $request->query($k)])
            ->filter(fn ($v) => is_string($v) && trim($v) !== '')->all();
        $validator = Validator::make($filters, ['q' => ['max:100'], 'from' => ['date_format:Y-m-d'], 'to' => ['date_format:Y-m-d'], 'sent' => ['in:yes,no']]);
        if ($validator->fails()) {
            return redirect()->route('damaged.index')->withErrors($validator);
        }
        $query = DamagedStock::query()
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where('name', 'like', "%{$term}%"))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->whereDate('damaged_on', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->whereDate('damaged_on', '<=', $d))
            ->when($filters['sent'] ?? null, fn ($q, $sent) => $sent === 'yes' ? $q->whereNotNull('sent_back_on') : $q->whereNull('sent_back_on'));

        // Damaged empties live on the crate ledger; they are listed here beside the damaged drinks.
        $crates = $request->user()->hasPermission('crates.view')
            ? CrateEntry::where('crates_damaged', '>', 0)->with(['customer', 'crateType', 'user'])
                ->when($filters['q'] ?? null, fn ($q, $term) => $q->whereHas('crateType', fn ($t) => $t->where('name', 'like', "%{$term}%")))
                ->when($filters['from'] ?? null, fn ($q, $d) => $q->whereDate('entry_date', '>=', $d))
                ->when($filters['to'] ?? null, fn ($q, $d) => $q->whereDate('entry_date', '<=', $d))
                ->orderByDesc('entry_date')->orderByDesc('id')->get()
            : collect();

        $suppliers = Supplier::orderBy('name')->get();

        return view('stock.damaged', [
            'suppliers' => $suppliers,
            'usual' => $suppliers->first(fn (Supplier $s) => stripos($s->name, 'NBC') !== false || stripos($s->name, 'Nigerian Bottling') !== false)?->id,
            'today' => $this->purchases->today($request->user()->business_id),
            'crates' => $crates,
            'records' => (clone $query)->with(['user', 'saleReturn', 'supplier'])->orderByDesc('damaged_on')->orderByDesc('id')->paginate(25)->withQueryString(),
            'filters' => $filters,
            'waiting' => DamagedStock::where('status', 'pending')->count(),
            'count' => (clone $query)->approved()->count(),
            'units' => (float) (clone $query)->approved()->sum('base_units'),
            'value' => (int) (clone $query)->approved()->sum('value'),
        ]);
    }

    public function sendBack(Request $request)
    {
        $v = $request->validate([
            'records' => ['required', 'array', 'max:200'],
            'records.*' => ['integer'],
            'supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')->where('business_id', $request->user()->business_id)->whereNull('deleted_at')],
            'sent_back_on' => ['required', 'date_format:Y-m-d'],
        ], ['records.required' => 'Tick at least one record first.'], ['supplier_id' => 'supplier', 'sent_back_on' => 'date']);
        $supplier = Supplier::findOrFail($v['supplier_id']);
        $count = $this->damages->sendBack($request->user(), $v['records'], $supplier, $v['sent_back_on']);

        return back()->with('success', "{$count} ".Str::plural('record', $count)." marked as sent back to {$supplier->name}.");
    }

    public function keepBack(Request $request, DamagedStock $record)
    {
        $this->damages->keepBack($request->user(), $record);

        return back()->with('success', "{$record->number()} is back in the damaged pile.");
    }

    public function approve(Request $request, DamagedStock $record)
    {
        $this->damages->decide($request->user(), $record, 'approved');

        return back()->with('success', "{$record->number()} approved. Those drinks are no longer in sellable stock.");
    }

    public function reject(Request $request, DamagedStock $record)
    {
        $this->damages->decide($request->user(), $record, 'rejected');

        return back()->with('success', "{$record->number()} rejected. Stock has not changed.");
    }

    public function create(Request $request)
    {
        $bid = $request->user()->business_id;

        return view('stock.damage-form', [
            'choices' => $this->purchases->choices($bid, activeOnly: false),
            'today' => $this->purchases->today($bid),
            'token' => (string) Str::uuid(),
            'approver' => $request->user()->hasPermission('stock_adjustments.approve'),
        ]);
    }

    public function store(Request $request)
    {
        $v = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'what' => ['required', 'regex:/^\d+:\d*:\d*$/'],
            'qty' => ['required', 'string', 'max:20'],
            'reason' => ['required', Rule::in(array_keys(DamagedStock::REASONS))],
            'note' => ['nullable', 'string', 'max:500'],
            'damaged_on' => ['required', 'date_format:Y-m-d'],
            'confirm' => ['accepted'],
        ], ['what.required' => 'Choose the product.', 'confirm.accepted' => 'Tick the box to confirm these cannot be sold.']) + ['note' => null];
        $record = $this->damages->record($request->user(), $v);
        $to = $request->user()->hasPermission('stock_adjustments.view') ? 'damaged.index' : 'products.index';

        return redirect()->route($to)->with('success', "{$record->number()} recorded. ".($record->status === 'approved'
            ? 'Those drinks are no longer in sellable stock.' : 'Stock changes when the owner or manager approves it.'));
    }
}
