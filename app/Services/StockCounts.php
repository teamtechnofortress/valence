<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockCount;
use App\Models\StockCountItem;
use App\Models\User;
use App\Support\Money;
use App\Support\Quantity;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock counts with the approval gate (spec Section 9). Saving a count never changes stock.
 * Approval adds the difference that was found, so drinks sold or received after the count
 * are not undone.
 */
class StockCounts
{
    public function __construct(private Settings $settings) {}

    /** Everything that can be counted, keyed "product:variant". */
    public function sheet(): Collection
    {
        $rows = collect();
        foreach (Product::with('variants')->orderBy('name')->orderBy('id')->get() as $p) {
            foreach ($p->has_variants ? $p->variants : [null] as $v) {
                $rows->put("{$p->id}:".$v?->id, [
                    'product_id' => $p->id,
                    'variant_id' => $v?->id,
                    'name' => $p->name.($v ? ' ('.$v->label().')' : ''),
                    'sku' => $v?->sku ?? $p->sku,
                    'unit' => $p->unit,
                    'stock' => (string) ($v?->stock ?? $p->stock),
                    'cost' => (int) ($v?->cost ?? $p->cost),
                ]);
            }
        }

        return $rows;
    }

    public function draft(User $user): ?StockCount
    {
        return StockCount::with('items')->where('status', 'draft')->where('user_id', $user->id)->latest('id')->first();
    }

    /** Rows already waiting for a decision; counting them again would apply a difference twice. */
    public function waiting(): array
    {
        return StockCountItem::whereIn('stock_count_id', StockCount::where('status', 'pending')->select('id'))
            ->get()->map->key()->unique()->values()->all();
    }

    /** @param  array{token: string, counted: array, note: ?string}  $data */
    public function save(User $user, array $data, bool $submit): StockCount
    {
        abort_unless($user->hasPermission('stock_adjustments.create'), 403, 'Your role may not count stock.');

        // The same count sent twice is the same count.
        if ($done = StockCount::where('client_token', $data['token'])->where('status', '!=', 'draft')->first()) {
            return $done;
        }
        $sheet = $this->sheet();
        $counted = $this->read($user, $sheet, $data['counted']);
        if (! $counted) {
            $this->fail('counted', 'Enter the counted quantity for at least one product.');
        }

        try {
            return DB::transaction(function () use ($user, $data, $sheet, $counted, $submit) {
                // Hold the products so two counts of the same drinks are saved one after the other.
                Product::whereIn('id', $sheet->only(array_keys($counted))->pluck('product_id'))->lockForUpdate()->get();

                $draft = $this->draft($user);
                $before = $draft?->items->keyBy->key() ?? collect();
                $count = $draft ?? StockCount::create(['store_id' => $user->store()?->id, 'user_id' => $user->id, 'client_token' => $data['token']]);

                if ($submit && $busy = array_intersect(array_keys($counted), $this->waiting())) {
                    $this->fail('counted', 'Already waiting for approval: '.$sheet->only($busy)->pluck('name')->implode(', ').'. Have that count approved or rejected first.');
                }

                $count->items()->delete();
                $total = 0;
                foreach ($counted as $key => $quantity) {
                    $row = $sheet[$key];
                    // A figure kept from the draft stays measured against the stock of the day it was counted.
                    $old = $before->get($key);
                    $recorded = $old && $this->milli($old->counted) === $this->milli($quantity) ? $old->recorded : $row['stock'];
                    $milli = $this->milli($quantity) - $this->milli($recorded);
                    $value = (int) round($milli * $row['cost'] / 1000);
                    $total += $value;
                    $count->items()->create([
                        'product_id' => $row['product_id'],
                        'product_variant_id' => $row['variant_id'],
                        'name' => $row['name'],
                        'unit' => $row['unit'],
                        'recorded' => $recorded,
                        'counted' => $quantity,
                        'variance' => number_format($milli / 1000, 3, '.', ''),
                        'unit_cost' => $row['cost'],
                        'value' => $value,
                    ]);
                }
                $count->update(['client_token' => $data['token'], 'note' => $data['note'], 'variance_value' => $total]);

                if (! $submit) {
                    return $count;
                }
                $count->update(['status' => 'pending', 'counted_at' => now(), 'number' => 'ADJ-'.str_pad((string) $count->id, 6, '0', STR_PAD_LEFT)]);
                ActivityLogger::log('create', 'Stock Adjustments', "{$count->number}: counted {$count->items()->count()} product(s), difference "
                    .Money::format($total).' — waiting for approval', $user);

                if ($this->smallEnough($user->business_id, $count)) {
                    $this->post($user, $count);
                    $count->update(['status' => 'approved', 'decided_at' => now(), 'auto_approved' => true]);
                    ActivityLogger::log('approve', 'Stock Adjustments', "{$count->number} approved automatically (below the limit set in Settings)", $user);
                }

                return $count;
            });
        } catch (UniqueConstraintViolationException $e) {
            return StockCount::where('client_token', $data['token'])->first() ?? throw $e;
        }
    }

    public function discard(User $user): void
    {
        $this->draft($user)?->delete();
    }

    public function approve(User $user, StockCount $count): void
    {
        $this->decide($user, $count, 'approved', null);
    }

    public function reject(User $user, StockCount $count, ?string $why): void
    {
        $this->decide($user, $count, 'rejected', $why);
    }

    private function decide(User $user, StockCount $count, string $status, ?string $why): void
    {
        abort_unless($user->hasPermission('stock_adjustments.approve'), 403, 'Your role may not approve stock adjustments.');

        DB::transaction(function () use ($user, $count, $status, $why) {
            $count = StockCount::whereKey($count->id)->lockForUpdate()->firstOrFail();
            if ($count->status === $status) {
                return;
            }
            if ($count->status !== 'pending') {
                $this->fail('count', 'This count is not waiting for approval.');
            }
            if ($status === 'approved') {
                $this->post($user, $count);
            }
            $count->update(['status' => $status, 'decided_by' => $user->id, 'decided_at' => now(), 'decision_note' => $why]);
            ActivityLogger::log($status === 'approved' ? 'approve' : 'reject', 'Stock Adjustments',
                "{$count->number} {$status}: difference ".Money::format($count->variance_value).($why ? ". {$why}" : ''), $user);
        });
    }

    /** The only place a count changes stock. */
    private function post(User $user, StockCount $count): void
    {
        $negative = (bool) $this->settings->get($user->business_id, 'negative_stock');

        foreach ($count->items()->get() as $item) {
            $milli = $this->milli($item->variance);
            if ($milli === 0) {
                continue;
            }
            $change = ['stock' => DB::raw('ROUND(stock + '.sprintf('%.3F', $milli / 1000).', 3)')];
            Product::withTrashed()->whereKey($item->product_id)->update($change);
            if ($item->product_variant_id) {
                ProductVariant::whereKey($item->product_variant_id)->update($change);
            }
            $left = $item->product_variant_id
                ? ProductVariant::whereKey($item->product_variant_id)->value('stock')
                : Product::withTrashed()->whereKey($item->product_id)->value('stock');
            if ((float) $left < 0 && ! $negative) {
                $this->fail('count', "{$item->name} has been sold or moved since the count and would fall below zero. Reject this and count it again.");
            }
        }
    }

    /** The owner may let tiny differences through; ₦0 (the default) means none. */
    private function smallEnough(int $businessId, StockCount $count): bool
    {
        $limit = (int) $this->settings->get($businessId, 'stock_adjust_auto_approve_below');
        $different = $count->items()->get()->filter(fn ($i) => $this->milli($i->variance) !== 0);

        return $limit > 0
            && $different->every(fn ($i) => $i->unit_cost > 0) // without a cost the size of the difference is unknown
            && $different->sum(fn ($i) => abs($i->value)) < $limit;
    }

    /** @return array<string, string> the rows that were filled in */
    private function read(User $user, Collection $sheet, array $input): array
    {
        $decimals = (bool) $this->settings->get($user->business_id, 'decimal_quantity');
        $counted = [];
        foreach ($input as $key => $raw) {
            if (! is_scalar($raw) || trim((string) $raw) === '') {
                continue; // not counted
            }
            $row = $sheet->get($key) ?? $this->fail('counted', 'One of the products is no longer there. Reload the page.');
            $quantity = Quantity::normalize($raw);
            if ($quantity === null || ! preg_match('/^\d{1,9}(\.\d{1,3})?$/', $quantity)) {
                $this->fail('counted', "The count for {$row['name']} must be a number, 0 or more.");
            }
            if ($this->milli($quantity) % 1000 !== 0 && ! $decimals && $this->milli($row['stock']) % 1000 === 0) {
                $this->fail('counted', 'Decimal quantities are switched off in Settings.');
            }
            $counted[$key] = $quantity;
        }

        return $counted;
    }

    private function milli(string|int|float $quantity): int
    {
        return (int) round((float) $quantity * 1000);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
