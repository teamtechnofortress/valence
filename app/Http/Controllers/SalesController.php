<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Models\Refund;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Services\Checkout;
use App\Services\Refunds;
use App\Services\SaleDeletion;
use App\Services\SalesImport;
use App\Services\Settings;
use App\Support\Csv;
use App\Support\Money;
use App\Support\Quantity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Sales History — /sales (spec Section 8): Overview, Refunded History, detail, refunds, CSV. */
class SalesController extends Controller
{
    private const CSV_COLUMNS = ['Sale Number', 'Date', 'Time', 'Customer', 'Staff', 'Item', 'SKU', 'Quantity',
        'Bulk Unit', 'Units Per', 'Unit Price', 'Line Total', 'Subtotal', 'Discount', 'Tax', 'Total', 'Payments',
        'Amount Paid', 'Status', 'Refund Date', 'Refunded Amount', 'Refund Method', 'Refund Reason', 'Refunded By', 'Returned Value'];

    private const FILTERS = ['q', 'method', 'from', 'to', 'min', 'max'];

    public function __construct(protected Settings $settings, protected Checkout $checkout) {}

    public function index(Request $request)
    {
        [$tab, $filters, $invalid] = $this->filters($request);
        if ($invalid) {
            return $invalid;
        }

        $query = $this->filtered($request, $tab, $filters);

        $stats = null;
        if ($tab === 'overview' && $request->user()->hasPermission('sales.view_overview')) {
            $stats = $this->stats($query);
        }

        $sales = $this->ordered($query, $tab)
            ->with(['customer', 'user', 'payments', 'credit', 'refund.user'])->withCount('items')
            ->paginate(25)->withQueryString();

        $bid = $request->user()->business_id;

        return view('sales.index', [
            'tab' => $tab,
            'filters' => $filters,
            'sales' => $sales,
            'stats' => $stats,
            'returns' => $tab === 'refunded' ? $this->returns($request, $filters) : null,
            // Include methods already used, so switching one off in Settings does not hide its sales.
            'methods' => collect($this->checkout->tenders($bid))
                ->merge(Payment::distinct()->pluck('method'))->unique()->values(),
        ]);
    }

    /** @return array{total: int, count: int, items: float} */
    protected function stats(Builder $query): array
    {
        // Refunded, cancelled and returned sales are not sales any more; part returns come off the rest.
        $kept = (clone $query)->where('status', 'completed');

        return [
            'total' => (int) (clone $kept)->sum('total') - (int) (clone $kept)->sum('returned_total'),
            'count' => (clone $kept)->count(),
            'items' => (float) SaleItem::whereIn('sale_id', (clone $kept)->select('id'))
                // 1.0 * keeps SQLite from doing whole-number division.
                ->selectRaw('COALESCE(SUM(CASE WHEN service_id IS NULL THEN base_units - 1.0 * base_units * returned_quantity / quantity ELSE quantity - returned_quantity END), 0) AS n')
                ->value('n'),
        ];
    }

    public function show(Request $request, Sale $sale)
    {
        $this->authorizeView($request, $sale);
        $sale->load(['items', 'payments', 'credit.payments', 'invoice', 'delivery.driver', 'customer', 'user', 'store', 'refund.user', 'returns.user']);
        $user = $request->user();
        $received = $sale->moneyReceived();

        return view('sales.show', [
            'sale' => $sale,
            'tenders' => $this->checkout->tenders($request->user()->business_id),
            'received' => $received,
            // Money only goes back on the owner's say; a sale with returns is finished under Returns.
            'canRefund' => $user->hasPermission('sales.refund') && $sale->status === 'completed' && $sale->source !== 'import'
                && $sale->returns->where('status', '!=', 'swapped')->isEmpty() && ($received === 0 || $user->isOwner()),
        ]);
    }

    public function refund(Request $request, Sale $sale, Refunds $refunds)
    {
        $this->authorizeView($request, $sale);
        $v = $request->validate([
            'method' => ['nullable', 'string', 'max:60'],
            'reason' => ['required', 'string', 'max:500'],
            'confirm' => ['accepted'],
        ], ['confirm.accepted' => 'Tick the box to confirm the refund.']);

        $refunds->process($request->user(), $sale, $v['method'] ?? null, $v['reason']);

        return redirect()->route('sales.show', $sale)->with('success', "{$sale->number} refunded. Stock has been restored.");
    }

    public function destroy(Request $request, Sale $sale, SaleDeletion $deletion)
    {
        $this->authorizeView($request, $sale);
        $deletion->delete($request->user(), $sale);

        return redirect()->route('sales.index')->with('success', "{$sale->number} deleted.");
    }

    public function export(Request $request)
    {
        [$tab, $filters, $invalid] = $this->filters($request);
        if ($invalid) {
            return $invalid;
        }

        // Read everything before streaming, while the request's business scope is certainly in force.
        $sales = $this->ordered($this->filtered($request, $tab, $filters), $tab)
            ->with(['customer', 'user', 'payments', 'items.product', 'items.variant', 'refund.user'])->get();

        $zone = $this->settings->get($request->user()->business_id, 'timezone');
        $rows = [];
        foreach ($sales as $sale) {
            $refund = $sale->refund;
            foreach ($sale->items as $item) {
                $rows[] = [
                    $sale->number,
                    fmt_date($sale->sold_at),
                    $sale->sold_at->copy()->setTimezone($zone)->format('H:i'),
                    Csv::safe($sale->customer?->name ?? 'Walk-in Customer'),
                    Csv::safe($sale->user->name),
                    Csv::safe($item->name),
                    Csv::safe($item->variant?->sku ?? $item->product?->sku),
                    $this->number($item->quantity),
                    Csv::safe($item->bulk_unit),
                    $item->units_per_bulk,
                    Money::toInput($item->unit_price),
                    Money::toInput($item->line_total),
                    Money::toInput($sale->subtotal),
                    Money::toInput($sale->discount),
                    Money::toInput($sale->tax),
                    Money::toInput($sale->total),
                    Csv::safe($sale->payments->map(fn ($p) => $p->method.':'.Money::toInput($p->amount))->implode('|')),
                    Money::toInput($sale->amount_paid),
                    $sale->status,
                    $refund ? fmt_date($refund->refunded_at) : '',
                    $refund ? Money::toInput($refund->amount) : '',
                    Csv::safe($refund?->method),
                    Csv::safe($refund?->reason),
                    Csv::safe($refund?->user->name),
                    Money::toInput($sale->returned_total),
                ];
            }
        }

        $name = ($tab === 'refunded' ? 'refunded-sales-' : 'sales-').Carbon::now($zone)->format('Y-m-d').'.csv';

        return $this->download($name, [self::CSV_COLUMNS, ...$rows]);
    }

    public function template(): StreamedResponse
    {
        return $this->download('sales-import-template.csv', [
            ['Sale Number', 'Date', 'Time', 'Customer', 'Staff', 'Item', 'SKU', 'Quantity', 'Bulk Unit', 'Units Per', 'Unit Price', 'Discount', 'Tax', 'Total', 'Payments'],
            ['OLD-1001', '2026-01-15', '14:30', 'Walk-in Customer', 'Ada', 'Malt 33cl', '', '2', '', '1', '400', '0', '0', '800', 'Cash'],
            ['OLD-1002', '2026-01-16', '09:05', 'Mama Nkechi', 'Ada', 'Lager 60cl', '', '1', 'Crate', '24', '33000', '0', '0', '34000', 'Card:30000|Cash:4000'],
            ['OLD-1002', '2026-01-16', '09:05', 'Mama Nkechi', 'Ada', 'Water 75cl', '', '5', '', '1', '200', '0', '0', '34000', 'Card:30000|Cash:4000'],
        ]);
    }

    public function import(Request $request, SalesImport $import)
    {
        $user = $request->user();
        abort_unless($user->hasPermission('sales.edit') && $user->hasPermission('sales.backdate'), 403,
            'Importing past sales needs both the Edit Sales and Back-date Sales permissions.');

        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:2048']]);

        [$header, $records] = Csv::read($request->file('file')->getRealPath());
        $result = $import->run($user, $header, $records);

        if ($result['problems']) {
            return back()->withErrors(['file' => array_merge(['Nothing was imported. Fix these and upload again:'], array_slice($result['problems'], 0, 20))]);
        }

        return redirect()->route('sales.index')->with('success', "Imported {$result['count']} past sale(s). Stock was not changed.");
    }

    // ---- Helpers ------------------------------------------------------------

    /** @return array{0: string, 1: array, 2: mixed} tab, usable filters, and a redirect when a filter is invalid. */
    protected function filters(Request $request): array
    {
        $tab = $request->query('tab') === 'refunded' ? 'refunded' : 'overview';
        $input = collect(self::FILTERS)->mapWithKeys(fn ($k) => [$k => $request->query($k)])
            ->filter(fn ($v) => is_string($v) && $v !== '')->all();

        $validator = Validator::make($input, [
            'q' => ['string', 'max:100'],
            'method' => ['string', 'max:60'],
            'from' => ['date_format:Y-m-d'],
            'to' => ['date_format:Y-m-d', isset($input['from']) ? 'after_or_equal:from' : 'string'],
            // The length cap keeps the kobo figure inside an integer.
            'min' => ['bail', 'string', 'max:15', Quantity::rule()],
            'max' => ['bail', 'string', 'max:15', Quantity::rule()],
        ], [
            'to.after_or_equal' => 'The “to” date is before the “from” date.',
            'min.max' => 'The minimum amount is too large.',
            'max.max' => 'The maximum amount is too large.',
        ]);

        if ($validator->fails()) {
            $route = redirect()->route('sales.index', $tab === 'refunded' ? ['tab' => $tab] : []);

            return [$tab, [], $route->withErrors($validator)->withInput($input)];
        }

        return [$tab, $input, null];
    }

    protected function filtered(Request $request, string $tab, array $f): Builder
    {
        $zone = $this->settings->get($request->user()->business_id, 'timezone');
        $from = isset($f['from']) ? Carbon::parse($f['from'], $zone)->startOfDay()->utc() : null;
        $to = isset($f['to']) ? Carbon::parse($f['to'], $zone)->endOfDay()->utc() : null;
        $dates = fn (Builder $q, string $column) => $q
            ->when($from, fn ($q) => $q->where($column, '>=', $from))
            ->when($to, fn ($q) => $q->where($column, '<=', $to));

        $query = Sale::query()->visibleTo($request->user());

        // The date filter means "refunded on" in Refunded History and "sold on" in Overview.
        $tab === 'refunded'
            ? $query->where('status', 'refunded')->whereHas('refund', fn ($q) => $dates($q, 'refunded_at'))
            : $dates($query, 'sold_at');

        if (isset($f['q']) && ($term = trim($f['q'])) !== '') {
            $like = "%{$term}%";
            $query->where(function (Builder $q) use ($term, $like) {
                $q->where('number', 'like', $like)
                    ->orWhere('external_ref', 'like', $like)
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like)->orWhere('phone', 'like', $like))
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like))
                    ->orWhereHas('items', fn ($i) => $i->where('name', 'like', $like));
                if (stripos('Walk-in Customer', $term) !== false) {
                    $q->orWhereNull('customer_id');
                }
            });
        }

        if (isset($f['method'])) {
            $f['method'] === Checkout::CREDIT
                ? $query->whereHas('credit')
                : $query->whereHas('payments', fn ($q) => $q->where('method', $f['method']));
        }

        if (isset($f['min'])) {
            $query->where('total', '>=', Money::parse(Quantity::normalize($f['min'])));
        }
        if (isset($f['max'])) {
            $query->where('total', '<=', Money::parse(Quantity::normalize($f['max'])));
        }

        return $query;
    }

    /** Returns that took money off a sale; shown in Refunded History beside whole refunds. */
    private function returns(Request $request, array $f)
    {
        $zone = $this->settings->get($request->user()->business_id, 'timezone');
        $term = trim($f['q'] ?? '');

        return SaleReturn::query()->with(['sale', 'customer', 'user'])
            ->where('value', '>', 0)
            ->whereHas('sale', fn ($q) => $q->visibleTo($request->user()))
            ->when(isset($f['from']), fn ($q) => $q->where('returned_at', '>=', Carbon::parse($f['from'], $zone)->startOfDay()->utc()))
            ->when(isset($f['to']), fn ($q) => $q->where('returned_at', '<=', Carbon::parse($f['to'], $zone)->endOfDay()->utc()))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('number', 'like', "%{$term}%")
                ->orWhereHas('sale', fn ($s) => $s->where('number', 'like', "%{$term}%"))
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$term}%"))))
            ->orderByDesc('returned_at')->orderByDesc('id')
            ->paginate(25, ['*'], 'rpage')->withQueryString();
    }

    protected function ordered(Builder $query, string $tab): Builder
    {
        if ($tab === 'refunded') {
            $query->orderByDesc(Refund::select('refunded_at')->whereColumn('refunds.sale_id', 'sales.id'));
        } else {
            $query->orderByDesc('sold_at');
        }

        return $query->orderByDesc('id');
    }

    protected function authorizeView(Request $request, Sale $sale): void
    {
        $user = $request->user();
        abort_unless($sale->user_id === $user->id || $user->hasPermission('dashboard.view_all_team'), 403, 'You can only open your own sales.');
    }

    private function number(string|float $quantity): string
    {
        $s = number_format((float) $quantity, 3, '.', '');

        return rtrim(rtrim($s, '0'), '.');
    }

    private function download(string $name, array $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel reads names with accents correctly
            foreach ($rows as $row) {
                fputcsv($out, $row, escape: '');
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
