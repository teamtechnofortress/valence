<?php

namespace App\Services;

use App\Models\CrateEntry;
use App\Models\CrateType;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Empty crates (spec Section 14). There is one ledger and every screen adds it up.
 * Nothing here touches drink stock or a sale total.
 */
class Crates
{
    public const BALANCE = 'SUM(crates_out) - SUM(crates_returned) - SUM(crates_damaged)';

    public function __construct(private Settings $settings) {}

    public function today(int $businessId): string
    {
        return Carbon::now($this->settings->get($businessId, 'timezone'))->toDateString();
    }

    /** A line sold by the crate, of a drink that has a crate type, sends that many whole crates out. */
    public function goOut(User $user, Sale $sale, SaleItem $item, ?Product $product): void
    {
        if (! $sale->customer_id || ! $product?->crate_type_id) {
            return; // walk-in customers have no account to owe crates
        }
        $crates = (int) floor((float) $item->quantity);
        if ($crates < 1 || strcasecmp($item->bulk_unit ?: (string) $product->unit, 'Crate') !== 0) {
            return;
        }

        CrateEntry::create([
            'customer_id' => $sale->customer_id,
            'crate_type_id' => $product->crate_type_id,
            'sale_id' => $sale->id,
            'sale_item_id' => $item->id,
            'user_id' => $user->id,
            'crates_out' => $crates,
            'entry_date' => $sale->sold_at->copy()->setTimezone($this->settings->get($user->business_id, 'timezone'))->toDateString(),
        ]);
    }

    /**
     * Drinks have come back on a return, refund or cancellation: their crates came with them.
     *
     * @param  int  $left  thousandths of the line the customer still has
     */
    public function drinksBack(User $user, SaleItem $item, int $left, ?int $saleReturnId = null): void
    {
        $entries = CrateEntry::where('sale_item_id', $item->id)->orderBy('id')->get();
        $out = (int) $entries->sum('crates_out');
        $change = min($out, intdiv($left, 1000)) - $out;
        if ($change >= 0) {
            return;
        }

        CrateEntry::create([
            'customer_id' => $entries->first()->customer_id,
            'crate_type_id' => $entries->first()->crate_type_id,
            'sale_id' => $item->sale_id,
            'sale_item_id' => $item->id,
            'sale_return_id' => $saleReturnId,
            'user_id' => $user->id,
            'crates_out' => $change,
            'entry_date' => $this->today($user->business_id),
        ]);
    }

    /** One row per customer and crate type, with out, returned, damaged and balance added up. */
    public function ledger(): Builder
    {
        return CrateEntry::query()
            ->select('customer_id', 'crate_type_id')
            ->selectRaw('SUM(crates_out) AS total_out, SUM(crates_returned) AS total_returned, SUM(crates_damaged) AS total_damaged, '.self::BALANCE.' AS balance')
            ->groupBy('customer_id', 'crate_type_id');
    }

    /** What one customer has had, per crate type. */
    public function forCustomer(int $customerId): Collection
    {
        return $this->ledger()->where('customer_id', $customerId)->with('crateType')->get()
            ->sortBy(fn ($row) => $row->crateType->name)->values();
    }

    public function balance(int $customerId, int $crateTypeId): int
    {
        return (int) CrateEntry::where('customer_id', $customerId)->where('crate_type_id', $crateTypeId)
            ->selectRaw(self::BALANCE.' AS balance')->value('balance');
    }

    /** @param array{token: string, customer_id: int|string, crate_type_id: int|string, returned: int, damaged: int, entry_date: string, note: ?string} $input */
    public function recordReturn(User $user, array $input): CrateEntry
    {
        abort_unless($user->hasPermission('crates.manage'), 403, 'Your role does not have permission to record crate returns.');

        // The same form submitted twice is the same return.
        if ($existing = CrateEntry::where('client_token', $input['token'])->first()) {
            return $existing;
        }

        $returned = (int) $input['returned'];
        $damaged = (int) $input['damaged'];
        if ($returned + $damaged < 1) {
            $this->fail('returned', 'Enter how many crates came back, or how many are damaged.');
        }
        if ($input['entry_date'] > $this->today($user->business_id)) {
            $this->fail('entry_date', 'A return cannot be dated in the future.');
        }
        $type = CrateType::find($input['crate_type_id']) ?? $this->fail('crate_type_id', 'Choose the crate type.');

        try {
            return DB::transaction(function () use ($user, $input, $returned, $damaged, $type) {
                // Hold the customer so two returns of the same crates are checked one after the other.
                $customer = Customer::withTrashed()->lockForUpdate()->find($input['customer_id'])
                    ?? $this->fail('customer_id', 'That customer was not found.');

                $owed = $this->balance($customer->id, $type->id);
                if ($returned + $damaged > $owed) {
                    $this->fail('returned', $owed > 0
                        ? "{$customer->name} has only {$owed} × {$type->name} to give back."
                        : "{$customer->name} does not owe any {$type->name}.");
                }

                $entry = CrateEntry::create([
                    'customer_id' => $customer->id,
                    'crate_type_id' => $type->id,
                    'user_id' => $user->id,
                    'crates_returned' => $returned,
                    'crates_damaged' => $damaged,
                    'entry_date' => $input['entry_date'],
                    'note' => $input['note'] ?? null,
                    'client_token' => $input['token'],
                ]);

                ActivityLogger::log('create', 'Empty Crates', "{$customer->name}: {$returned} × {$type->name} returned"
                    .($damaged ? ", {$damaged} damaged" : '').'. Balance '.($owed - $returned - $damaged).'.', $user);

                return $entry;
            });
        } catch (UniqueConstraintViolationException $e) {
            return CrateEntry::where('client_token', $input['token'])->first() ?? throw $e;
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
