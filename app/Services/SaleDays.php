<?php

namespace App\Services;

use App\Models\Sale;

/**
 * Which day each part of a sale belongs to, for the reports and the dashboard. The sale counts on
 * the day it was made; goods returned or refunded on a later day come off that later day. What
 * comes back the same day is simply netted off the sale.
 */
class SaleDays
{
    /** Load these on the sales first. */
    public const RELATIONS = ['items', 'returns.items', 'refund'];

    /**
     * The sale's own day first (left out when it was cancelled that same day), then one entry for
     * each later return. Added up, the entries always equal the sale as it stands now.
     *
     * @return list<array{at: \Illuminate\Support\Carbon, day: string, sold: bool, counts: bool, gross: int, deducted: int, net: int,
     *     tax: int, discount: int, listed: int, lines: list<array{item: \App\Models\SaleItem, quantity: float, gross: int, cost: int}>}>
     */
    public static function of(Sale $sale, string $zone): array
    {
        $day = fn ($at) => $at->copy()->setTimezone($zone)->toDateString();
        $soldOn = $day($sale->sold_at);
        $total = (int) $sale->total;

        $back = ['value' => 0, 'qty' => []]; // came back on the day of the sale
        $later = [];
        $seen = ['value' => 0, 'qty' => []];
        $take = function (array &$into, int $value, array $quantities) {
            $into['value'] += $value;
            foreach ($quantities as $id => $quantity) {
                $into['qty'][$id] = ($into['qty'][$id] ?? 0) + $quantity;
            }
        };
        $add = function ($at, int $value, array $quantities) use (&$back, &$later, &$seen, $take, $day, $soldOn) {
            $take($seen, $value, $quantities);
            if ($day($at) <= $soldOn) {
                $take($back, $value, $quantities);
            } else {
                $later[] = ['at' => $at, 'value' => $value, 'qty' => $quantities];
            }
        };

        foreach ($sale->returns->where('status', '!=', 'swapped')->sortBy('returned_at') as $return) {
            $add($return->returned_at, (int) $return->value,
                $return->items->groupBy('sale_item_id')->map(fn ($rows) => (float) $rows->sum('quantity'))->all());
        }
        if ($sale->refund) {
            $add($sale->refund->refunded_at, $sale->netTotal(), $sale->items->mapWithKeys(
                fn ($i) => [$i->id => (float) $i->quantity - (float) $i->returned_quantity])->all());
        }

        // Anything taken off with no dated record behind it stays on the day of the sale.
        $completed = $sale->status === 'completed';
        $take($back, max(0, ($completed ? (int) $sale->returned_total : $total) - $seen['value']), $sale->items->mapWithKeys(
            fn ($i) => [$i->id => max(0, (float) ($completed ? $i->returned_quantity : $i->quantity) - ($seen['qty'][$i->id] ?? 0))])->all());

        $net = $total - $back['value'];
        $left = $sale->items->mapWithKeys(fn ($i) => [$i->id => (float) $i->quantity - ($back['qty'][$i->id] ?? 0)])->all();
        $share = fn ($item, string $column, float $quantity) => (int) round($column === 'cost'
            ? $item->unit_cost * $quantity
            : $item->line_total * $quantity / max(0.001, (float) $item->quantity));

        $entries = [];
        if ($sale->status !== 'cancelled' || $later) {
            $lines = [];
            foreach ($sale->items as $item) {
                if ($left[$item->id] > 0.0005) {
                    $lines[] = ['item' => $item, 'quantity' => $left[$item->id],
                        'gross' => $share($item, 'gross', $left[$item->id]), 'cost' => $share($item, 'cost', $left[$item->id])];
                }
            }
            $entries[] = [
                'at' => $sale->sold_at, 'day' => $soldOn, 'sold' => true, 'counts' => $completed || $later !== [],
                'gross' => $total, 'deducted' => $back['value'], 'net' => $net,
                'tax' => $sale->keptShare($sale->tax, $net),
                'discount' => $sale->keptShare($sale->discount, $net),
                'listed' => $sale->keptShare($sale->subtotal, $net),
                'lines' => $lines,
            ];
        }

        foreach ($later as $event) {
            $after = $net - $event['value'];
            $lines = [];
            foreach ($sale->items as $item) {
                $quantity = $event['qty'][$item->id] ?? 0;
                if ($quantity <= 0) {
                    continue;
                }
                $now = $left[$item->id] - $quantity;
                $lines[] = ['item' => $item, 'quantity' => -$quantity,
                    'gross' => $share($item, 'gross', $now) - $share($item, 'gross', $left[$item->id]),
                    'cost' => $share($item, 'cost', $now) - $share($item, 'cost', $left[$item->id])];
                $left[$item->id] = $now;
            }
            $entries[] = [
                'at' => $event['at'], 'day' => $day($event['at']), 'sold' => false, 'counts' => false,
                'gross' => 0, 'deducted' => $event['value'], 'net' => -$event['value'],
                'tax' => $sale->keptShare($sale->tax, $after) - $sale->keptShare($sale->tax, $net),
                'discount' => $sale->keptShare($sale->discount, $after) - $sale->keptShare($sale->discount, $net),
                'listed' => $sale->keptShare($sale->subtotal, $after) - $sale->keptShare($sale->subtotal, $net),
                'lines' => $lines,
            ];
            $net = $after;
        }

        return $entries;
    }
}
