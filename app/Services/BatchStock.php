<?php

namespace App\Services;

use App\Models\Batch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * How much of each batch is probably still on the shelf. Sales are not recorded against batches,
 * so this assumes the drinks that expire first are sold first: whatever is in stock belongs to
 * the batches that expire last.
 */
class BatchStock
{
    public function __construct(private Settings $settings) {}

    /** Every batch with two extra values: `left` (base units) and `state` (expired | soon | ok | gone). */
    public function all(int $businessId): Collection
    {
        $today = Carbon::now($this->settings->get($businessId, 'timezone'))->startOfDay()->toDateString();
        $until = Carbon::parse($today)->addDays((int) $this->settings->get($businessId, 'expiry_alert_days'))->toDateString();
        $batches = Batch::with(['product' => fn ($q) => $q->withTrashed(), 'variant', 'purchase', 'supply'])->get();

        foreach ($batches->groupBy(fn ($b) => "{$b->product_id}:{$b->product_variant_id}") as $group) {
            $first = $group->first();
            $stock = max(0, (float) ($first->product_variant_id ? $first->variant?->stock : $first->product?->stock));

            // Dated batches take the stock first (latest expiry first), so an alert is never hidden by an undated one.
            $order = $group->sort(fn ($a, $b) => [$b->expiry_date !== null, $b->expiry_date?->toDateString(), $b->id]
                <=> [$a->expiry_date !== null, $a->expiry_date?->toDateString(), $a->id]);

            foreach ($order as $batch) {
                $left = min(max(0, (float) $batch->quantity), $stock);
                $stock -= $left;
                $expiry = $batch->expiry_date?->toDateString();
                $batch->left = round($left, 3);
                $batch->state = match (true) {
                    $batch->left <= 0 => 'gone',
                    $expiry !== null && $expiry < $today => 'expired',
                    $expiry !== null && $expiry <= $until => 'soon',
                    default => 'ok',
                };
            }
        }

        return $batches;
    }

    /** Products with expired or soon-to-expire drinks still in stock. */
    public function expiringProductIds(int $businessId): array
    {
        return $this->all($businessId)->whereIn('state', ['expired', 'soon'])->pluck('product_id')->unique()->values()->all();
    }
}
