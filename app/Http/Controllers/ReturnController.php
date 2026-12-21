<?php

namespace App\Http\Controllers;

use App\Models\HeldLoad;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Services\Checkout;
use App\Services\Returns;
use App\Services\Settings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Returns & Cancellations — /sales/returns (spec Section 8). */
class ReturnController extends Controller
{
    public function __construct(private Settings $settings, private Checkout $checkout) {}

    public function index(Request $request)
    {
        $filters = collect(['q', 'from', 'to', 'reason', 'status'])->mapWithKeys(fn ($k) => [$k => $request->query($k)])
            ->filter(fn ($v) => is_string($v) && $v !== '')->all();

        $validator = Validator::make($filters, [
            'q' => ['string', 'max:100'],
            'from' => ['date_format:Y-m-d'],
            'to' => ['date_format:Y-m-d', isset($filters['from']) ? 'after_or_equal:from' : 'string'],
            'reason' => ['in:'.implode(',', array_keys(SaleReturn::REASONS))],
            'status' => ['in:'.implode(',', array_keys(SaleReturn::STATUSES))],
        ], ['to.after_or_equal' => 'The “to” date is before the “from” date.']);

        if ($validator->fails()) {
            return redirect()->route('sales.returns')->withErrors($validator);
        }

        $zone = $this->settings->get($request->user()->business_id, 'timezone');
        $returns = SaleReturn::query()
            ->with(['sale', 'customer', 'user'])
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('returned_at', '>=', Carbon::parse($d, $zone)->startOfDay()->utc()))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->where('returned_at', '<=', Carbon::parse($d, $zone)->endOfDay()->utc()))
            ->when($filters['reason'] ?? null, fn ($q, $v) => $q->where('reason', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['q'] ?? null, fn (Builder $q, $term) => $q->where(fn (Builder $w) => $w
                ->where('number', 'like', "%{$term}%")
                ->orWhereHas('sale', fn ($s) => $s->where('number', 'like', "%{$term}%"))
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$term}%"))))
            ->orderByDesc('returned_at')->orderByDesc('id')
            ->paginate(25)->withQueryString();

        return view('returns.index', ['returns' => $returns, 'filters' => $filters]);
    }

    /** Step 1 pick the sale, step 2 enter what came back, step 3 check the outcome and confirm. */
    public function create(Request $request, Returns $service)
    {
        $user = $request->user();
        $methods = $this->checkout->tenders($user->business_id);

        if (! $request->filled('sale')) {
            $term = is_string($request->query('q')) ? Str::limit(trim($request->query('q')), 100, '') : '';
            $sales = Sale::query()->with(['customer', 'credit'])
                ->where('status', 'completed')->where('source', '!=', 'import')
                ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                    ->where('number', 'like', "%{$term}%")
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$term}%")->orWhere('phone', 'like', "%{$term}%"))))
                ->orderByDesc('sold_at')->orderByDesc('id')->limit(20)->get();

            return view('returns.create', ['sale' => null, 'sales' => $sales, 'term' => $term]);
        }

        $sale = Sale::with(['items', 'payments', 'credit', 'customer', 'returns'])->findOrFail((int) $request->query('sale'));

        $plan = $problem = null;
        if ($request->boolean('preview')) {
            try {
                $plan = $request->query('action') === 'hold'
                    ? $service->planHold($user, $sale, $request->query())
                    : $service->plan($user, $sale, $request->query());
            } catch (ValidationException $e) {
                $problem = collect($e->errors())->flatten()->first();
            }
        }

        $input = [
            'qty' => (array) $request->query('qty', []),
            'reason' => (string) $request->query('reason', ''),
            'action' => $request->query('action') === 'hold' ? 'hold' : 'stock',
            'method' => (string) $request->query('method', ''),
            'note' => Str::limit((string) $request->query('note', ''), 500, ''),
        ];

        return view('returns.create', [
            'sale' => $sale,
            'plan' => $plan,
            'problem' => $problem,
            'input' => $input,
            // Walk-in customers have no account to hold credit.
            'methods' => $sale->customer_id ? [...$methods, Checkout::STORE_CREDIT] : $methods,
            'token' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request, Returns $service)
    {
        $v = $request->validate([
            'sale' => ['required', 'integer'],
            'token' => ['required', 'string', 'max:64'],
            'qty' => ['required', 'array', 'max:200'],
            'action' => ['nullable', 'in:stock,hold'],
            'reason' => ['required_unless:action,hold', 'nullable', 'string', 'max:30'],
            'method' => ['nullable', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:500'],
            'confirm' => ['accepted'],
        ], ['confirm.accepted' => 'Tick the box to confirm.']);

        $sale = Sale::findOrFail($v['sale']);
        if (($v['action'] ?? 'stock') === 'hold') {
            $service->hold($request->user(), $sale, $v);

            return redirect()->route('sales.returns.held')->with('success', 'Kept aside for the salesman. Stock and debt are unchanged.');
        }
        $return = $service->record($request->user(), $sale, $v);

        return redirect()->route('sales.returns.show', $return)->with('success', "{$return->number} recorded.");
    }

    /** Unsold drinks kept aside for salesmen, with the choice to put them back in stock or mark them sold. */
    public function held()
    {
        $loads = HeldLoad::with(['sale', 'customer'])->whereRaw('quantity - stocked_quantity - sold_quantity > 0')
            ->orderBy('held_at')->orderBy('id')->get();

        return view('returns.held', ['groups' => $loads->groupBy(fn (HeldLoad $l) => $l->customer?->name ?? 'Walk-in Customer')->sortKeys()]);
    }

    public function release(Request $request, HeldLoad $heldLoad, Returns $service)
    {
        $v = $request->validate([
            'action' => ['required', 'in:stock,sold'],
            'qty' => ['nullable', 'string', 'max:12'],
            'token' => ['required', 'string', 'max:64'],
        ]);

        $service->release($request->user(), $heldLoad, $v['action'], $v['qty'] ?? null, $v['token']);

        return redirect()->route('sales.returns.held')->with('success', $v['action'] === 'stock'
            ? "{$heldLoad->name} is back in stock and the debt or wallet is corrected."
            : "{$heldLoad->name} marked as sold. The debt stays until he pays it.");
    }

    public function show(SaleReturn $saleReturn)
    {
        return view('returns.show', ['return' => $saleReturn->load(['items', 'sale', 'customer', 'user'])]);
    }
}
