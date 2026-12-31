<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Credit;
use App\Models\Customer;
use App\Models\DamagedStock;
use App\Models\Delivery;
use App\Models\Expense;
use App\Models\Purchase;
use App\Models\Register;
use App\Models\SaleReturn;
use App\Models\SavedSale;
use App\Models\StockCount;
use App\Models\Supplier;
use App\Services\BatchStock;
use App\Services\Crates;
use App\Services\Expenses;
use App\Services\Reports;
use App\Services\Settings;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * The website's daily lists, laid out for the phone: every list answers with rows of
 * title, sub line, right-hand figure, badge and detail lines, so one screen can show them all.
 */
class ModuleController extends Controller
{
    private const CREDIT_STATUSES = ['unpaid' => 'Nothing paid', 'part' => 'Part paid', 'overdue' => 'Overdue', 'settled' => 'Settled', 'cancelled' => 'Cancelled'];

    private const BATCH_SHOW = ['in_stock' => 'In stock', 'expiring' => 'Expiring', 'expired' => 'Expired', 'all' => 'All'];

    public function saved(Request $request): JsonResponse
    {
        $sales = SavedSale::visibleTo($request->user())->with(['user', 'customer'])->orderBy('id')->paginate(25);

        return $this->page($sales, fn (SavedSale $sale) => $this->row(
            $sale->customer?->name ?? 'Walk-in Customer',
            $sale->user->name.' · '.fmt_datetime($sale->updated_at),
            money($sale->total),
            lines: [$this->count($sale->itemCount(), 'item').' waiting'],
        ));
    }

    public function returns(Request $request): JsonResponse
    {
        $term = $this->term($request);
        $status = $this->choice($request, 'status', array_keys(SaleReturn::STATUSES));
        $returns = SaleReturn::query()->with(['sale', 'customer', 'user'])
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($term, fn ($q) => $q->where(fn ($w) => $w
                ->where('number', 'like', "%{$term}%")
                ->orWhereHas('sale', fn ($s) => $s->where('number', 'like', "%{$term}%"))
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$term}%"))))
            ->orderByDesc('returned_at')->orderByDesc('id')->paginate(25);

        return $this->page($returns, fn (SaleReturn $return) => $this->row(
            $return->number.' · '.($return->customer?->name ?? 'Walk-in Customer'),
            fmt_datetime($return->returned_at).' · '.$return->sale->number,
            $return->status === 'swapped' ? '—' : money($return->value),
            SaleReturn::STATUSES[$return->status],
            $return->status === 'swapped' ? 'off' : 'ok',
            [SaleReturn::REASONS[$return->reason], $return->settlement(), 'Recorded by '.$return->user->name],
        ), chips: SaleReturn::STATUSES);
    }

    public function credits(Request $request): JsonResponse
    {
        $businessId = $request->user()->business_id;
        $today = Carbon::now(app(Settings::class)->get($businessId, 'timezone'))->toDateString();
        $left = Credit::OUTSTANDING_SQL;
        $term = $this->term($request);
        $status = $this->choice($request, 'status', array_keys(self::CREDIT_STATUSES));

        $credits = Credit::with(['customer', 'sale'])
            ->when($term, fn ($q) => $q->where(fn ($w) => $w
                ->whereHas('customer', fn ($c) => $c->search($term))
                ->orWhereHas('sale', fn ($s) => $s->where('number', 'like', "%{$term}%"))
                ->orWhere('description', 'like', "%{$term}%")))
            ->when($status, fn ($q) => match ($status) {
                'unpaid' => $q->owing()->where('amount_paid', 0),
                'part' => $q->owing()->where('amount_paid', '>', 0),
                'overdue' => $q->owing()->whereDate('due_date', '<', $today),
                'settled' => $q->where('status', '!=', 'cancelled')->whereRaw("{$left} <= 0"),
                'cancelled' => $q->where('status', 'cancelled'),
            })
            ->orderByDesc('started_on')->orderByDesc('id')->paginate(25);

        $owed = fn ($q) => (int) $q->sum(DB::raw($left));

        return $this->page($credits, function (Credit $credit) use ($today) {
            [$tone, $word] = $credit->state($today);

            return $this->row(
                $credit->customer->name.($credit->customer->isSalesman() ? ' (salesman)' : ''),
                $credit->reference().' · '.($credit->isStandalone() ? ($credit->description ?: 'Debt, no sale') : 'Credit sale'),
                money($credit->outstanding()),
                $word,
                $tone,
                ['Owed '.money($credit->amount_owed).' · paid '.money($credit->amount_paid), 'Due '.$this->day($credit->due_date)],
            );
        }, [
            ['label' => 'Total owed to you', 'value' => money($owed(Credit::owing()))],
            ['label' => 'Overdue', 'value' => money($owed(Credit::owing()->whereDate('due_date', '<', $today)))],
        ], self::CREDIT_STATUSES);
    }

    public function registers(Request $request): JsonResponse
    {
        $sees = $request->user()->hasPermission('reports.view');
        $registers = Register::with('openedBy')->orderByDesc('id')->paginate(25);

        return $this->page($registers, function (Register $register) use ($sees) {
            $closed = $register->status === 'closed';
            $lines = ['Opened by '.$register->openedBy->name, 'Opening float '.($register->opening_float === null ? '—' : money($register->opening_float))];
            if ($closed && $sees) {
                $lines[] = 'Expected '.money($register->expected).' · counted '.money($register->counted);
                $lines[] = 'Difference '.money($register->variance);
            }

            return $this->row(
                fmt_datetime($register->opened_at),
                $closed ? 'Closed '.fmt_datetime($register->closed_at) : 'Open now',
                null,
                $closed ? 'Closed' : 'Open',
                $closed ? 'off' : 'ok',
                $lines,
            );
        });
    }

    public function categories(Request $request): JsonResponse
    {
        $term = $this->term($request);
        $categories = Category::withCount('products')->when($term, fn ($q) => $q->where('name', 'like', "%{$term}%"))
            ->orderBy('name')->paginate(50);

        return $this->page($categories, fn (Category $category) => $this->row(
            $category->name, null, $this->count($category->products_count, 'product'),
        ));
    }

    public function adjustments(Request $request): JsonResponse
    {
        $status = $this->choice($request, 'status', array_keys(StockCount::STATUSES)) ?? 'pending';
        $counts = StockCount::with(['counter', 'decider'])->withCount('items')
            ->withCount(['items as different_count' => fn ($q) => $q->where('variance', '!=', 0)])
            ->where('status', $status)->orderByDesc('id')->paginate(25);

        return $this->page($counts, fn (StockCount $count) => $this->row(
            $count->number ?? 'Stock count',
            fmt_datetime($count->counted_at).' · '.$count->counter->name,
            money($count->variance_value),
            StockCount::STATUSES[$count->status],
            ['pending' => 'plan', 'approved' => 'ok', 'rejected' => 'bad'][$count->status] ?? 'off',
            [$count->items_count.' products counted, '.$count->different_count.' different'],
        ), chips: StockCount::STATUSES, firstChip: false);
    }

    public function damaged(Request $request): JsonResponse
    {
        $term = $this->term($request);
        $sent = $this->choice($request, 'sent', ['yes', 'no']);
        $records = DamagedStock::query()->with(['user', 'supplier'])
            ->when($term, fn ($q) => $q->where('name', 'like', "%{$term}%"))
            ->when($sent, fn ($q) => $sent === 'yes' ? $q->whereNotNull('sent_back_on') : $q->whereNull('sent_back_on'))
            ->orderByDesc('damaged_on')->orderByDesc('id')->paginate(25);
        $approved = DamagedStock::query()->approved();

        return $this->page($records, fn (DamagedStock $record) => $this->row(
            $record->name,
            $record->number().' · '.$this->day($record->damaged_on).' · '.$record->user->name,
            money($record->value),
            ucfirst($record->status),
            ['pending' => 'plan', 'approved' => 'ok', 'rejected' => 'bad'][$record->status] ?? 'off',
            array_values(array_filter([
                (float) $record->quantity.' × '.$record->unitLabel().' · '.$record->reasonLabel(),
                $record->sent_back_on ? 'Sent back to '.$record->supplier?->name.' on '.$this->day($record->sent_back_on) : null,
            ])),
        ), [
            ['label' => 'Records', 'value' => number_format((clone $approved)->count())],
            ['label' => 'Value lost', 'value' => money((int) (clone $approved)->sum('value'))],
        ], ['yes' => 'Sent back', 'no' => 'Not sent back'], param: 'sent');
    }

    public function batches(Request $request): JsonResponse
    {
        $show = $this->choice($request, 'show', array_keys(self::BATCH_SHOW)) ?? 'in_stock';
        $term = mb_strtolower($this->term($request));
        $shown = app(BatchStock::class)->all($request->user()->business_id)
            ->filter(fn ($b) => match ($show) {
                'in_stock' => $b->state !== 'gone',
                'expiring' => in_array($b->state, ['soon', 'expired'], true),
                'expired' => $b->state === 'expired',
                default => true,
            })
            ->filter(fn ($b) => $term === '' || str_contains(mb_strtolower("{$b->batch_no} {$b->product?->name}"), $term))
            ->sort(fn ($a, $b) => [$a->expiry_date === null, $a->expiry_date?->toDateString(), $a->id] <=> [$b->expiry_date === null, $b->expiry_date?->toDateString(), $b->id])
            ->values();
        $page = LengthAwarePaginator::resolveCurrentPage();
        $batches = new LengthAwarePaginator($shown->forPage($page, 25), $shown->count(), 25, $page);
        $states = ['expired' => ['bad', 'Expired'], 'soon' => ['plan', 'Expiring soon'], 'ok' => ['ok', 'In stock'], 'gone' => ['off', 'Sold out']];

        return $this->page($batches, fn ($batch) => $this->row(
            ($batch->product?->name ?? 'Product').($batch->variant ? ' ('.$batch->variant->label().')' : ''),
            'Batch '.($batch->batch_no ?? '—').' · expires '.($batch->expiry_date ? $this->day($batch->expiry_date) : '—'),
            $batch->left.' '.$batch->product?->unit,
            $states[$batch->state][1],
            $states[$batch->state][0],
            ['Received '.(float) $batch->quantity.' '.$batch->product?->unit],
        ), chips: self::BATCH_SHOW, param: 'show', firstChip: false);
    }

    public function crates(Request $request): JsonResponse
    {
        $term = $this->term($request);
        $status = $this->choice($request, 'status', ['outstanding', 'settled']);
        $crates = app(Crates::class);
        $rows = $crates->ledger()->with(['customer', 'crateType'])
            ->when($term, fn ($q) => $q->whereIn('customer_id', Customer::withTrashed()->search($term)->select('id')))
            ->when($status === 'outstanding', fn ($q) => $q->havingRaw(Crates::BALANCE.' <> 0'))
            ->when($status === 'settled', fn ($q) => $q->havingRaw(Crates::BALANCE.' = 0'))
            ->orderByRaw(Crates::BALANCE.' DESC')->orderBy('customer_id')->orderBy('crate_type_id')->paginate(25);
        $all = $crates->ledger()->get();

        return $this->page($rows, fn ($row) => $this->row(
            $row->customer->name,
            $row->crateType->name,
            $row->balance > 0 ? number_format($row->balance).' owed' : ($row->balance < 0 ? number_format(-$row->balance).' extra' : 'Settled'),
            lines: ['Taken '.number_format($row->total_out).' · returned '.number_format($row->total_returned).' · damaged '.number_format($row->total_damaged)],
            tone: $row->balance > 0 ? 'bad' : 'ok',
        ), [
            ['label' => 'Crates out with customers', 'value' => number_format((int) $all->where('balance', '>', 0)->sum('balance'))],
            ['label' => 'Customers holding crates', 'value' => number_format($all->where('balance', '>', 0)->unique('customer_id')->count())],
        ], ['outstanding' => 'Still owed', 'settled' => 'Settled']);
    }

    public function deliveries(Request $request): JsonResponse
    {
        $term = $this->term($request);
        $state = $this->choice($request, 'status', [...array_keys(Delivery::STATUSES), 'cancelled']);
        $deliveries = Delivery::with(['sale.invoice', 'customer', 'driver'])
            ->when($state, fn ($q) => $q->inState($state))
            ->when($term, fn ($q) => $q->whereHas('customer', fn ($c) => $c->search($term)))
            ->orderByDesc('delivery_date')->orderByDesc('id')->paginate(25);

        return $this->page($deliveries, function (Delivery $delivery) {
            [$tone, $word] = $delivery->badge();

            return $this->row(
                $delivery->reference().' · '.($delivery->customer?->name ?? 'Walk-in Customer'),
                $this->day($delivery->delivery_date),
                null,
                $word,
                $tone,
                array_values(array_filter([
                    $delivery->address ? 'To '.$delivery->address : null,
                    $delivery->driverName() ? 'Driver '.$delivery->driverName().($delivery->vehicleName() ? ' · '.$delivery->vehicleName() : '') : null,
                ])),
            );
        }, chips: [...Delivery::STATUSES, 'cancelled' => 'Cancelled']);
    }

    public function purchases(Request $request): JsonResponse
    {
        $term = $this->term($request);
        $status = $this->choice($request, 'status', array_keys(Purchase::STATUSES));
        $query = Purchase::query()
            ->when($term, fn ($q) => $q->where(fn ($w) => $w->where('number', 'like', "%{$term}%")->orWhere('invoice_no', 'like', "%{$term}%")))
            ->when($status, fn ($q) => $q->withPaymentStatus($status));
        $left = Purchase::BALANCE_SQL;

        return $this->page((clone $query)->with('supplier')->orderByDesc('purchase_date')->orderByDesc('id')->paginate(25), function (Purchase $purchase) {
            $balance = $purchase->balance();
            [$tone, $word] = $balance <= 0 ? ['ok', 'Paid'] : ($purchase->amount_paid > 0 ? ['plan', 'Partial'] : ['bad', 'Unpaid']);

            return $this->row(
                $purchase->number.' · '.$purchase->supplier->name,
                $this->day($purchase->purchase_date),
                money($purchase->netTotal()),
                $word,
                $tone,
                ['Paid '.money($purchase->amount_paid).' · balance '.money($balance), $purchase->due_date ? 'Due '.$this->day($purchase->due_date) : null],
            );
        }, [
            ['label' => 'Purchases', 'value' => number_format((clone $query)->count())],
            ['label' => 'Still to pay', 'value' => money((int) (clone $query)->whereRaw("{$left} > 0")->sum(DB::raw($left)))],
        ], Purchase::STATUSES);
    }

    public function suppliers(Request $request): JsonResponse
    {
        $suppliers = Supplier::search($this->term($request))->orderBy('name')->orderBy('id')->paginate(25);

        return $this->page($suppliers, fn (Supplier $supplier) => $this->row(
            $supplier->name,
            $supplier->contact_person,
            $supplier->phone,
            lines: array_values(array_filter([$supplier->email, $supplier->address])),
        ));
    }

    public function expenses(Request $request): JsonResponse
    {
        $category = $this->choice($request, 'category', Expense::CATEGORIES);
        $query = Expense::query()->when($category, fn ($q) => $q->where('category', $category));
        $monthStart = Carbon::now(app(Settings::class)->get($request->user()->business_id, 'timezone'))->startOfMonth()->toDateString();

        return $this->page((clone $query)->with('user')->orderByDesc('expense_date')->orderByDesc('id')->paginate(25), fn (Expense $expense) => $this->row(
            $expense->category,
            $this->day($expense->expense_date).' · '.$expense->user->name,
            money($expense->amount),
            Expense::STATUSES[$expense->status],
            ['pending' => 'plan', 'approved' => 'ok', 'rejected' => 'bad'][$expense->status],
            array_values(array_filter([$expense->note, $expense->reference ? 'Receipt '.$expense->reference : null])),
        ) + ['id' => $expense->id, 'can_decide' => $expense->status === 'pending' && $request->user()->isOwner()], [
            ['label' => 'Waiting for approval', 'value' => (clone $query)->where('status', 'pending')->count().' · '.money((int) (clone $query)->where('status', 'pending')->sum('amount'))],
            ['label' => 'Spent this month (approved)', 'value' => money((int) (clone $query)->approved()->whereDate('expense_date', '>=', $monthStart)->sum('amount'))],
        ], array_combine(Expense::CATEGORIES, Expense::CATEGORIES), param: 'category');
    }

    public function approveExpense(Request $request, Expense $expense, Expenses $expenses): JsonResponse
    {
        $expenses->decide($request->user(), $expense, true);

        return response()->json(['message' => 'Approved.']);
    }

    public function rejectExpense(Request $request, Expense $expense, Expenses $expenses): JsonResponse
    {
        $expenses->decide($request->user(), $expense, false);

        return response()->json(['message' => 'Rejected.']);
    }

    /** The reports this person may open. */
    public function reports(Request $request): JsonResponse
    {
        return response()->json(['data' => collect(Reports::LIST)
            ->filter(fn ($report, $key) => $this->mayOpen($request, $key))
            ->map(fn ($report, $key) => ['id' => $key, 'title' => $report[0], 'sub' => $report[1]])->values()]);
    }

    /** One report for a period: its cards, then each table as rows. */
    public function report(Request $request, string $report): JsonResponse
    {
        abort_unless(isset(Reports::LIST[$report]), 404);
        abort_unless($this->mayOpen($request, $report), 403, 'This report needs “View All Team Transactions”.');

        $service = app(Reports::class);
        $today = $service->today($request->user()->business_id);
        $input = array_filter(['from' => $request->query('from'), 'to' => $request->query('to')], fn ($v) => is_string($v) && $v !== '');
        $input['to'] ??= $report === 'daily' ? ($input['from'] ?? $today) : max($today, $input['from'] ?? $today);
        $input['from'] ??= $report === 'daily' ? $input['to'] : Carbon::parse(min($input['to'], $today))->startOfMonth()->toDateString();

        Validator::make($input, [
            'from' => ['date_format:Y-m-d', 'after:1999-12-31'],
            'to' => ['date_format:Y-m-d', 'after_or_equal:from', 'before:2100-01-01'],
        ], ['to.after_or_equal' => 'The “To” date cannot be before the “From” date.'])->validate();

        $built = $service->build($report, $request->user(), $input);

        return response()->json([
            'title' => Reports::LIST[$report][0],
            'from' => $input['from'],
            'to' => $input['to'],
            'cards' => collect($built['cards'])->map(fn ($card) => ['label' => $card['label'], 'value' => $this->figure($card['value'], $card['type'])])->values(),
            'notes' => $built['notes'],
            'sections' => collect($built['tables'])->reject(fn ($table) => $table['excelOnly'])->map(function ($table) {
                $types = array_values($table['columns']);
                $names = array_keys($table['columns']);
                $line = fn (array $cells) => $this->row(
                    $this->figure($cells[0], $types[0]),
                    null,
                    isset($cells[1]) ? $this->figure($cells[1], $types[1]) : null,
                    lines: collect($cells)->slice(2)->map(fn ($value, $i) => $names[$i].': '.$this->figure($value, $types[$i]))->values()->all(),
                );

                return [
                    'title' => $table['title'],
                    'empty' => $table['empty'],
                    'rows' => collect($table['rows'])->map($line)->when($table['foot'], fn ($rows) => $rows->push($line($table['foot']) + ['bold' => true]))->values(),
                ];
            })->values(),
        ]);
    }

    private function mayOpen(Request $request, string $report): bool
    {
        return ! in_array($report, ['daily', 'financial', 'salesmen'], true) || $request->user()->hasPermission('dashboard.view_all_team');
    }

    private function figure(mixed $value, string $type): string
    {
        return match (true) {
            $value === null || $value === '' => '',
            $type === 'money' => money($value),
            $type === 'int' => number_format($value),
            $type === 'number' => rtrim(rtrim(number_format((float) $value, 3), '0'), '.'),
            default => (string) $value,
        };
    }

    /**
     * @param  list<string|null>  $lines
     * @return array<string, mixed>
     */
    private function row(string $title, ?string $sub = null, ?string $right = null, ?string $tag = null, string $tone = 'off', array $lines = []): array
    {
        return ['title' => $title, 'sub' => $sub, 'right' => $right, 'tag' => $tag, 'tone' => $tone, 'lines' => array_values(array_filter($lines))];
    }

    /**
     * @param  array<int, array{label: string, value: string}>  $cards
     * @param  array<string, string>  $chips  value => label, for the filter chips above the list
     */
    private function page(Paginator $page, callable $map, array $cards = [], array $chips = [], string $param = 'status', bool $firstChip = true): JsonResponse
    {
        return response()->json([
            'data' => collect($page->items())->map($map)->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
            'cards' => $cards,
            'chips' => ['param' => $param, 'all' => $firstChip, 'options' => collect($chips)->map(fn ($label, $key) => ['key' => (string) $key, 'label' => $label])->values()],
        ]);
    }

    private function term(Request $request): string
    {
        return trim($request->string('q')->value());
    }

    /** The asked-for value of a filter, or null when it is not one of the allowed ones. */
    private function choice(Request $request, string $key, array $allowed): ?string
    {
        $value = $request->query($key);

        return is_string($value) && in_array($value, $allowed, true) ? $value : null;
    }

    private function count(int|float $number, string $noun): string
    {
        return number_format($number, 0).' '.$noun.($number == 1 ? '' : 's');
    }

    private function day(mixed $date): string
    {
        return $date ? fmt_date(Carbon::parse($date)->toDateString().' 12:00') : '—';
    }
}
