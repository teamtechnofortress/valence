<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\HeldLoad;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Register;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\User;
use App\Support\Money;
use App\Support\Quantity;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Returns & Cancellations (spec Sections 8 and 21), following the client's rules:
 *  - A salesman's unsold drinks may instead be held for him: not in stock, still on his debt,
 *    until they are returned to stock or marked sold.
 *  - Good drinks go back into stock and their value first comes off what is still owed.
 *  - Anything beyond the debt is money already paid: only the owner may return it, as money or store credit.
 *  - Damaged drinks are swapped for the same drink free; the sale does not change.
 *  - A sale with nothing paid, returned in full, is cancelled and its debt cleared.
 */
class Returns
{
    public function __construct(private Settings $settings, private Checkout $checkout, private Damages $damages, private Crates $crates) {}

    /**
     * Work out what a return would do, without saving anything.
     *
     * @param  array{reason?: ?string, qty?: array<int|string, mixed>, method?: ?string}  $input
     */
    public function plan(User $user, Sale $sale, array $input): array
    {
        $sale->loadMissing(['items', 'payments', 'credit', 'customer', 'returns', 'heldLoads']);
        $this->guard($sale);

        $reason = (string) ($input['reason'] ?? '');
        if (! isset(SaleReturn::REASONS[$reason])) {
            $this->fail('reason', 'Choose a reason.');
        }
        $swap = $reason === 'damaged';
        $lines = $this->lines($user, $sale, (array) ($input['qty'] ?? []), $swap);

        $plan = ['reason' => $reason, 'swap' => $swap, 'lines' => $lines, 'value' => 0, 'debt' => 0,
            'back' => 0, 'money' => 0, 'method' => null, 'credit' => 0, 'status' => 'swapped'];

        if ($swap) {
            return $plan;
        }

        // Value what has come back so far as a share of the sale, so discount and tax follow it
        // and returning everything adds up to exactly the sale total.
        $gross = 0;
        $all = true;
        foreach ($sale->items as $item) {
            $sold = $this->milli($item->quantity);
            $back = $this->milli($item->returned_quantity) + ($lines[$item->id]['milli'] ?? 0);
            $gross += (int) round($item->line_total * ($back / $sold));
            $all = $all && $back >= $sold;
        }
        $returnedAfter = $all ? $sale->total : (int) round($sale->total * ($gross / $sale->subtotal));
        $plan['value'] = max(0, $returnedAfter - $sale->returned_total);
        $plan['status'] = $all && $sale->moneyReceived() === 0 ? 'cancelled' : 'returned';
        $plan['all'] = $all;
        $plan['debt'] = min($plan['value'], $sale->credit?->outstanding() ?? 0);
        $plan['back'] = $plan['value'] - $plan['debt'];

        if ($plan['back'] > 0) {
            $this->settle($user, $sale, $plan, (string) ($input['method'] ?? ''));
        }

        return $plan;
    }

    /**
     * Work out what holding unsold drinks for a salesman would do, without saving anything.
     *
     * @param  array{qty?: array<int|string, mixed>}  $input
     * @return array{hold: true, lines: array, value: int, owing: int}
     */
    public function planHold(User $user, Sale $sale, array $input): array
    {
        $sale->loadMissing(['items', 'credit', 'customer', 'returns', 'heldLoads']);
        $this->guard($sale);
        $lines = $this->lines($user, $sale, (array) ($input['qty'] ?? []), false);

        foreach ($lines as $id => $line) {
            $lines[$id]['value'] = $sale->subtotal > 0 ? (int) round($line['value'] * $sale->total / $sale->subtotal) : $line['value'];
        }

        return ['hold' => true, 'lines' => $lines, 'value' => (int) array_sum(array_column($lines, 'value')),
            'owing' => $sale->credit?->outstanding() ?? 0];
    }

    /**
     * Keep unsold drinks aside for the salesman. Stock, debt and money do not change.
     *
     * @param  array{qty?: array<int|string, mixed>}  $input
     * @return Collection<int, HeldLoad>
     */
    public function hold(User $user, Sale $sale, array $input)
    {
        abort_unless($user->hasPermission('returns.create'), 403, 'Your role does not have permission to record returns.');

        return DB::transaction(function () use ($user, $sale, $input) {
            $sale = Sale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            $plan = $this->planHold($user, $sale, $input);

            $held = collect($plan['lines'])->map(fn (array $line) => HeldLoad::create([
                'sale_id' => $sale->id,
                'sale_item_id' => $line['item']->id,
                'customer_id' => $sale->customer_id,
                'user_id' => $user->id,
                'name' => $line['item']->name,
                'quantity' => $line['quantity'],
                'value' => $line['value'],
                'held_at' => now(),
            ]))->values();

            ActivityLogger::log('return', 'Sales', "Unsold drinks held for {$this->who($sale)} on {$sale->number}: ".$this->describe($held).'. Not added to stock; the value stays on the debt.', $user);

            return $held;
        });
    }

    /**
     * Settle part or all of what is held: back into stock (the normal return rules then apply to the
     * debt or store credit), or sold again (nothing moves here; the money is paid off the debt as usual).
     */
    public function release(User $user, HeldLoad $held, string $action, ?string $quantity, string $token): void
    {
        abort_unless($user->hasPermission('returns.create'), 403, 'Your role does not have permission to record returns.');

        if (SaleReturn::where('client_token', $token)->exists()) {
            return;
        }

        DB::transaction(function () use ($user, $held, $action, $quantity, $token) {
            $held = HeldLoad::whereKey($held->id)->lockForUpdate()->firstOrFail();
            $left = $held->remainingMilli();
            $text = $quantity === null || trim($quantity) === '' ? $held->remaining() : Quantity::normalize($quantity);

            if ($text === null || ! preg_match('/^\d{1,7}(\.\d{1,3})?$/', $text) || $this->milli($text) === 0) {
                $this->fail('qty', 'Enter how many.');
            }
            if ($this->milli($text) > $left) {
                $this->fail('qty', 'Only '.$held->remaining()." of {$held->name} is being held.");
            }

            $column = $action === 'stock' ? 'stocked_quantity' : 'sold_quantity';
            $held->update([$column => number_format(((float) $held->{$column}) + $this->milli($text) / 1000, 3, '.', '')]);
            $sale = Sale::whereKey($held->sale_id)->firstOrFail();

            if ($action === 'sold') {
                ActivityLogger::log('return', 'Sales', "Held drinks sold again for {$this->who($sale)} on {$sale->number}: {$text} × {$held->name}. The debt is unchanged.", $user);

                return;
            }

            $this->write($user, $sale, [
                'token' => $token,
                'reason' => 'unsold',
                'qty' => [$held->sale_item_id => $text],
                'method' => $sale->customer_id ? Checkout::STORE_CREDIT : ($this->checkout->tenders($user->business_id)[0] ?? ''),
                'note' => 'Returned to stock from the load held for the salesman.',
            ]);
        });
    }

    private function guard(Sale $sale): void
    {
        if ($sale->source === 'import') {
            $this->fail('sale', 'This sale was imported as a historical record. It never moved stock here, so nothing can be returned.');
        }
        if ($sale->status !== 'completed') {
            $this->fail('sale', "This sale is already {$sale->status}.");
        }
    }

    private function who(Sale $sale): string
    {
        return $sale->customer?->name ?? 'a walk-in customer';
    }

    /** @param Collection<int, HeldLoad> $held */
    private function describe($held): string
    {
        return $held->map(fn (HeldLoad $h) => $this->number($this->milli($h->quantity))." × {$h->name}")->implode(', ');
    }

    /** @param array{token: string, reason?: ?string, qty?: array, method?: ?string, note?: ?string} $input */
    public function record(User $user, Sale $sale, array $input): SaleReturn
    {
        abort_unless($user->hasPermission('returns.create'), 403, 'Your role does not have permission to record returns.');

        return $this->write($user, $sale, $input);
    }

    /**
     * The return itself, for a caller that has already decided who may do it (cancelling an invoice).
     *
     * @param  array{token: string, reason?: ?string, qty?: array, method?: ?string, note?: ?string}  $input
     */
    public function write(User $user, Sale $sale, array $input): SaleReturn
    {
        // The same form submitted twice is the same return.
        if ($existing = SaleReturn::where('client_token', $input['token'])->first()) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($user, $sale, $input) {
                // Hold the sale so two returns of the same drinks are worked out one after the other.
                $sale = Sale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
                $plan = $this->plan($user, $sale, $input);

                $return = SaleReturn::create([
                    'sale_id' => $sale->id,
                    'customer_id' => $sale->customer_id,
                    'user_id' => $user->id,
                    'client_token' => $input['token'],
                    'reason' => $plan['reason'],
                    'note' => $input['note'] ?? null,
                    'status' => $plan['status'],
                    'value' => $plan['value'],
                    'debt_reduced' => $plan['debt'],
                    'money_back' => $plan['money'],
                    'refund_method' => $plan['method'],
                    'store_credit' => $plan['credit'],
                    'returned_at' => now(),
                ]);
                $return->update(['number' => 'RET-'.str_pad((string) $return->id, 6, '0', STR_PAD_LEFT)]);

                foreach ($plan['lines'] as $line) {
                    $this->apply($user, $return, $line, $plan['swap']);
                }

                if (! $plan['swap']) {
                    $this->settleSale($user, $sale, $plan);
                }

                $this->log($user, $sale, $return);

                return $return;
            });
        } catch (UniqueConstraintViolationException $e) {
            return SaleReturn::where('client_token', $input['token'])->first() ?? throw $e;
        }
    }

    /** @return array<int, array{item: SaleItem, milli: int, quantity: string, base: string, value: int}> keyed by sale item id */
    private function lines(User $user, Sale $sale, array $quantities, bool $swap): array
    {
        $decimals = (bool) $this->settings->get($user->business_id, 'decimal_quantity');
        $lines = [];

        foreach ($quantities as $id => $raw) {
            if (! is_scalar($raw) && $raw !== null) {
                $this->fail('qty', 'Every quantity must be a number.');
            }
            if (trim((string) $raw) === '') {
                continue;
            }
            $item = $sale->items->firstWhere('id', (int) $id) ?? $this->fail('qty', 'That item is not on this sale.');
            $text = Quantity::normalize($raw);
            if ($text === null || ! preg_match('/^\d{1,7}(\.\d{1,3})?$/', $text)) {
                $this->fail('qty', "The quantity for {$item->name} must be a number with at most 3 decimal places.");
            }
            $milli = $this->milli($text);
            if ($milli === 0) {
                continue;
            }
            $sold = $this->milli($item->quantity);
            if ($milli % 1000 !== 0 && ! $decimals && $sold % 1000 === 0) {
                $this->fail('qty', 'Decimal quantities are switched off in Settings.');
            }
            if ($swap && ! $item->product_id) {
                $this->fail('qty', "{$item->name} is a service; it cannot be damaged.");
            }
            $held = (int) $sale->heldLoads->where('sale_item_id', $item->id)->sum(fn (HeldLoad $h) => $h->remainingMilli());
            $left = $sold - $this->milli($item->returned_quantity) - $held - ($swap ? $this->milli($item->swapped_quantity) : 0);
            if ($milli > $left) {
                $this->fail('qty', 'Only '.$this->number($left)." of {$item->name} can still be ".($swap ? 'swapped.' : 'returned.'));
            }

            $lines[$item->id] = [
                'item' => $item,
                'milli' => $milli,
                'quantity' => $text,
                'base' => $item->product_id ? number_format((float) $item->base_units * $milli / $sold, 3, '.', '') : '0',
                'value' => (int) round($item->line_total * ($milli / $sold)),
            ];
        }

        if (! $lines) {
            $this->fail('qty', 'Enter a quantity for at least one item.');
        }

        return $lines;
    }

    /** Money already paid is going back: who may do it, and how. */
    private function settle(User $user, Sale $sale, array &$plan, string $method): void
    {
        if (! $user->isOwner()) {
            $this->fail('sale', 'These drinks are already paid for ('.Money::format($plan['back']).'). Only the owner can accept this return.');
        }

        if ($method === Checkout::STORE_CREDIT) {
            if (! $sale->customer_id) {
                $this->fail('method', 'A walk-in customer has no account to hold store credit. Choose how the money is returned.');
            }
            $plan['credit'] = $plan['back'];

            return;
        }

        if (! in_array($method, $this->checkout->tenders($user->business_id), true)) {
            $this->fail('method', 'Choose how '.Money::format($plan['back']).' goes back.');
        }

        // No more money goes back than money came in; the part bought with store credit returns as credit.
        $moneyIn = (int) $sale->payments->where('method', '!=', Checkout::STORE_CREDIT)->where('is_deposit', false)->sum('amount')
            + (int) $sale->credit?->amount_paid - (int) $sale->returns->sum('money_back');
        $plan['money'] = max(0, min($plan['back'], $moneyIn));
        $plan['credit'] = $plan['back'] - $plan['money'];
        $plan['method'] = $plan['money'] > 0 ? $method : null;
    }

    private function apply(User $user, SaleReturn $return, array $line, bool $swap): void
    {
        /** @var SaleItem $item */
        $item = $line['item'];
        $column = $swap ? 'swapped_quantity' : 'returned_quantity';
        $after = number_format(($this->milli($item->{$column}) + $line['milli']) / 1000, 3, '.', '');

        // Only if nobody else changed the line meanwhile.
        if (! SaleItem::whereKey($item->id)->where($column, $item->{$column})->update([$column => $after])) {
            $this->fail('sale', 'This sale changed while you were working on it. Check it and try again.');
        }

        $return->items()->create([
            'sale_item_id' => $item->id,
            'product_id' => $item->product_id,
            'product_variant_id' => $item->product_variant_id,
            'name' => $item->name,
            'quantity' => $line['quantity'],
            'base_units' => $line['base'],
            'value' => $line['value'],
            'damaged' => $swap,
        ]);

        // A damaged drink is swapped bottle for bottle; the customer keeps the crate.
        if (! $swap) {
            $this->crates->drinksBack($user, $item, $this->milli($item->quantity) - $this->milli($after), $return->id);
        }

        $units = (float) $line['base'];
        if (! $item->product_id || $units <= 0) {
            return; // services have no stock
        }

        // Good drinks go back on the shelf. A damaged one never does; its replacement leaves the shelf.
        $change = ['stock' => DB::raw('ROUND(stock '.($swap ? '-' : '+').' '.sprintf('%.3F', $units).', 3)')];
        Product::withTrashed()->whereKey($item->product_id)->update($change);
        if ($item->product_variant_id) {
            ProductVariant::whereKey($item->product_variant_id)->update($change);
        }

        if ($swap) {
            $this->damages->fromSwap($user, $return, $item, $units);
        }

        if ($swap && ! $this->settings->get($user->business_id, 'negative_stock')) {
            $left = $item->product_variant_id
                ? ProductVariant::whereKey($item->product_variant_id)->value('stock')
                : Product::withTrashed()->whereKey($item->product_id)->value('stock');
            if ($left !== null && (float) $left < 0) {
                $this->fail('qty', "Not enough good stock to replace {$item->name}.");
            }
        }
    }

    private function settleSale(User $user, Sale $sale, array $plan): void
    {
        $changes = ['returned_total' => $sale->returned_total + $plan['value']];
        if ($plan['all']) {
            $changes['status'] = $plan['status'];
        }

        if ($credit = $sale->credit) {
            $credit->amount_returned += $plan['debt'];
            if ($plan['status'] === 'cancelled') {
                $credit->status = 'cancelled';
            } elseif ($credit->outstanding() === 0 && $credit->status !== 'cancelled') {
                $credit->status = 'closed';
                $changes['payment_status'] = 'paid';
            }
            $credit->save();
        }
        $sale->update($changes);

        if ($plan['credit'] > 0) {
            Customer::withTrashed()->whereKey($sale->customer_id)->increment('store_credit', $plan['credit']);
        }

        if ($plan['money'] > 0 && $this->settings->get($user->business_id, 'cash_register')) {
            $sale->registerEntries()->create([
                'register_id' => Register::openFor($user, $sale->store_id)->id,
                'user_id' => $user->id,
                'type' => 'refund',
                'method' => $plan['method'],
                'amount' => -$plan['money'],
            ]);
        }
    }

    private function log(User $user, Sale $sale, SaleReturn $return): void
    {
        $what = $return->items()->get()->map(fn ($i) => $this->number($this->milli($i->quantity))." × {$i->name}")->implode(', ');
        $settled = $return->value > 0 ? ' '.Money::format($return->value).' taken off the sale ('.$return->settlement().').' : '';

        ActivityLogger::log(
            $return->money_back + $return->store_credit > 0 ? 'refund' : 'return',
            'Sales',
            "{$return->number} on {$sale->number}: ".SaleReturn::STATUSES[$return->status]." — {$what}.{$settled} Reason: ".SaleReturn::REASONS[$return->reason],
            $user,
        );
    }

    private function milli(string|int|float $quantity): int
    {
        return (int) round((float) $quantity * 1000);
    }

    private function number(int $milli): string
    {
        return rtrim(rtrim(number_format($milli / 1000, 3, '.', ''), '0'), '.');
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
