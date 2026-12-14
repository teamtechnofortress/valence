<?php

namespace App\Http\Controllers;

use App\Models\CrateEntry;
use App\Models\Customer;
use App\Services\ActivityLogger;
use App\Services\Crates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Empty Crates — /crates and /crates/return (spec Section 14). */
class CrateController extends Controller
{
    public function __construct(private Crates $crates) {}

    public function index(Request $request)
    {
        $filters = collect(['q', 'status', 'from', 'to'])->mapWithKeys(fn ($k) => [$k => $request->query($k)])
            ->filter(fn ($v) => is_string($v) && trim($v) !== '')->all();
        $validator = Validator::make($filters, [
            'q' => ['max:100'], 'status' => ['in:outstanding,settled'], 'from' => ['date_format:Y-m-d'], 'to' => ['date_format:Y-m-d'],
        ]);
        if ($validator->fails()) {
            return redirect()->route('crates.index')->withErrors($validator);
        }

        $query = $this->crates->ledger()->with(['customer', 'crateType'])
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->whereIn('customer_id', Customer::withTrashed()->search($term)->select('id')))
            ->when(($filters['status'] ?? null) === 'outstanding', fn ($q) => $q->havingRaw(Crates::BALANCE.' <> 0'))
            ->when(($filters['status'] ?? null) === 'settled', fn ($q) => $q->havingRaw(Crates::BALANCE.' = 0'));

        // The dates choose who had crates moving then; the figures shown are always the full ones.
        if (isset($filters['from']) || isset($filters['to'])) {
            $query->havingRaw('SUM(CASE WHEN entry_date >= ? AND entry_date <= ? THEN 1 ELSE 0 END) > 0',
                [$filters['from'] ?? '1000-01-01', $filters['to'] ?? '9999-12-31']);
        }

        $all = $this->crates->ledger()->get();

        return view('crates.index', [
            'rows' => $query->orderByRaw(Crates::BALANCE.' DESC')->orderBy('customer_id')->orderBy('crate_type_id')
                ->paginate(25)->withQueryString(),
            'filters' => $filters,
            'owed' => (int) $all->where('balance', '>', 0)->sum('balance'),
            'holders' => $all->where('balance', '>', 0)->unique('customer_id')->count(),
            'damaged' => (int) $all->sum('total_damaged'),
        ]);
    }

    public function create(Request $request)
    {
        $holding = $this->crates->ledger()->havingRaw(Crates::BALANCE.' > 0')->with(['customer', 'crateType'])->get()
            ->sortBy(fn ($row) => $row->customer->name.' '.$row->crateType->name)->values();

        return view('crates.return', [
            'holding' => $holding,
            'today' => $this->crates->today($request->user()->business_id),
            'token' => (string) Str::uuid(),
            'chosen' => ['customer' => (int) $request->query('customer'), 'type' => (int) $request->query('type')],
        ]);
    }

    /** Owner only. A crate return can be removed; crates that went out with a sale go when that sale is deleted. */
    public function destroy(Request $request, CrateEntry $entry)
    {
        abort_unless($request->user()->isOwner(), 403, 'Only the Owner can delete a crate record.');
        if ($entry->sale_id) {
            return back()->withErrors(['entry' => 'This crate record belongs to a sale. Delete or return the sale instead.']);
        }
        $entry->load(['customer', 'crateType']);
        $entry->delete();
        ActivityLogger::log('delete', 'Empty Crates', "Deleted a crate record for {$entry->customer->name}: {$entry->crates_returned} returned, {$entry->crates_damaged} damaged ({$entry->crateType->name})");

        return back()->with('success', 'Crate record deleted.');
    }

    public function store(Request $request)
    {
        $v = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'customer_id' => ['required', 'integer'],
            'crate_type_id' => ['required', 'integer'],
            'returned' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'damaged' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'entry_date' => ['required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'customer_id.required' => 'Choose the salesman.', 'crate_type_id.required' => 'Choose the crate type.',
            'returned.integer' => 'Crates are counted in whole numbers.', 'damaged.integer' => 'Crates are counted in whole numbers.',
        ]) + ['note' => null, 'returned' => 0, 'damaged' => 0];

        /** @var CrateEntry $entry */
        $entry = $this->crates->recordReturn($request->user(), $v);
        $left = $this->crates->balance($entry->customer_id, $entry->crate_type_id);

        return redirect()->route('crates.index')->with('success', "Saved. {$entry->customer->name} "
            .($left === 0 ? "has settled {$entry->crateType->name}." : "now owes {$left} × {$entry->crateType->name}."));
    }
}
