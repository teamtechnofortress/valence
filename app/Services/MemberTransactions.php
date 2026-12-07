<?php

namespace App\Services;

use App\Models\CreditPayment;
use App\Models\Payment;
use App\Models\Purchase;
use App\Models\Refund;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\StockCount;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What one team member has handled (spec Section 15, "Transactions"): the sales they made,
 * the returns and refunds they recorded, the debt payments they received, the purchases they
 * entered or received and the stock counts they submitted.
 */
class MemberTransactions
{
    public const TYPES = ['sale' => 'Sale', 'payment' => 'Debt payment', 'return' => 'Return', 'refund' => 'Refund', 'purchase' => 'Purchase', 'count' => 'Stock count'];

    public function __construct(private Settings $settings) {}

    /** @param  array{from: string, to: string, type: ?string}  $filters */
    public function list(User $member, array $filters): LengthAwarePaginator
    {
        $queries = $this->queries($member, $filters);
        $wanted = $filters['type'] ? [$filters['type'] => $queries[$filters['type']]] : $queries;

        $union = null;
        foreach ($wanted as $type => [$query, $when]) {
            $part = (clone $query)->selectRaw("'{$type}' as type, id, {$when} as happened_at")->toBase();
            $union = $union ? $union->unionAll($part) : $part;
        }

        $page = DB::query()->fromSub($union, 't')->orderByDesc('happened_at')->orderByDesc('id')->paginate(30)->withQueryString();

        $rows = collect($page->items())->groupBy('type')->map(fn ($mine, $type) => $this->load($type, $mine->pluck('id')->all()));

        return $page->through(fn ($t) => $rows[$t->type][$t->id]);
    }

    /** The sales figures are worked out as in the Staff Performance Report, so the two agree. */
    public function totals(User $member, array $filters): array
    {
        $q = $this->queries($member, $filters);
        $sales = (clone $q['sale'][0])->where('status', 'completed');

        return [
            'count' => (clone $sales)->count(),
            'sales' => (int) (clone $sales)->sum(DB::raw('total - returned_total')),
            'collected' => (int) (clone $q['payment'][0])->sum('amount'),
            'givenBack' => (clone $q['return'][0])->count() + (clone $q['refund'][0])->count(),
        ];
    }

    /** @return array<string, array{0: Builder, 1: string}> each kind of record, and its date column */
    private function queries(User $member, array $filters): array
    {
        $zone = $this->settings->get($member->business_id, 'timezone');
        $span = [
            Carbon::parse($filters['from'], $zone)->startOfDay()->utc(),
            Carbon::parse($filters['to'], $zone)->endOfDay()->utc(),
        ];
        $of = fn (Builder $query, string $when) => [$query->where($query->getModel()->getTable().'.user_id', $member->id)->whereBetween($when, $span), $when];

        return [
            'sale' => $of(Sale::query(), 'sold_at'),
            'payment' => $of(CreditPayment::query(), 'paid_at'),
            'return' => $of(SaleReturn::query(), 'returned_at'),
            'refund' => $of(Refund::query(), 'refunded_at'),
            'purchase' => $of(Purchase::query(), 'created_at'), // when they entered it; the invoice date has no time
            'count' => $of(StockCount::query(), 'counted_at'), // a draft has none, so it is left out
        ];
    }

    /** @return array<int, array> id => one row of the list */
    private function load(string $type, array $ids): array
    {
        // $link is [route, id, permission needed to open it]; $party is the customer or supplier.
        $row = fn (string $type, $at, string $reference, ?array $link, ?string $party, int $amount, string $detail) => compact('type', 'at', 'reference', 'link', 'party', 'amount', 'detail');
        $sale = fn (?int $id) => $id ? ['sales.show', $id, 'sales.view'] : null;
        $walkIn = 'Walk-in Customer';

        return match ($type) {
            'sale' => Sale::with(['customer', 'payments', 'credit'])->findMany($ids)->mapWithKeys(fn (Sale $s) => [$s->id => $row(
                'sale', $s->sold_at, $s->number, $sale($s->id), $s->customer?->name ?? $walkIn, (int) $s->total,
                $s->statusBadge()[1].' · '.($s->payments->map(fn (Payment $p) => $p->method)->unique()->implode(', ') ?: Checkout::CREDIT),
            )])->all(),
            'payment' => CreditPayment::with('credit.customer', 'credit.sale')->findMany($ids)->mapWithKeys(fn (CreditPayment $p) => [$p->id => $row(
                'payment', $p->paid_at, $p->credit->reference(), $sale($p->credit->sale_id), $p->credit->customer?->name, (int) $p->amount, $p->method,
            )])->all(),
            'return' => SaleReturn::with(['sale', 'customer'])->findMany($ids)->mapWithKeys(fn (SaleReturn $r) => [$r->id => $row(
                'return', $r->returned_at, "{$r->number} on {$r->sale->number}", $sale($r->sale_id), $r->customer?->name ?? $walkIn, (int) $r->value, $r->settlement(),
            )])->all(),
            'refund' => Refund::with('sale.customer')->findMany($ids)->mapWithKeys(fn (Refund $r) => [$r->id => $row(
                'refund', $r->refunded_at, "Refund of {$r->sale->number}", $sale($r->sale_id), $r->sale->customer?->name ?? $walkIn, (int) $r->amount,
                $r->method ? "Money back by {$r->method}" : 'No money returned',
            )])->all(),
            'purchase' => Purchase::with(['supplier', 'order'])->findMany($ids)->mapWithKeys(fn (Purchase $p) => [$p->id => $row(
                'purchase', $p->created_at, $p->invoice_no ?: "Purchase #{$p->id}", ['purchases.show', $p->id, 'purchases.view'], $p->supplier?->name, (int) $p->total,
                $p->badge()[1].($p->order ? " · Received on {$p->order->number}" : ''),
            )])->all(),
            'count' => StockCount::withCount('items')->findMany($ids)->mapWithKeys(fn (StockCount $c) => [$c->id => $row(
                'count', $c->counted_at, $c->number, ['stock.adjustments.show', $c->id, 'stock_adjustments.view'], null, (int) $c->variance_value,
                $c->badge()[1].' · '.$c->items_count.' '.Str::plural('product', $c->items_count).' · difference at cost',
            )])->all(),
        };
    }
}
