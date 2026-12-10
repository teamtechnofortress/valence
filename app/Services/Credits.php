<?php

namespace App\Services;

use App\Models\Credit;
use App\Models\CreditPayment;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Register;
use App\Models\Sale;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Standalone debts and debt payments (spec Sections 8 and 21).
 * Outstanding = amount − payments (− returns); every screen reads that one figure.
 * A standalone debt is not a sale: no stock moves and it is never revenue or profit.
 */
class Credits
{
    public function __construct(private Settings $settings, private Checkout $checkout, private AuthorizationCodes $codes) {}

    public function today(int $businessId): string
    {
        return Carbon::now($this->settings->get($businessId, 'timezone'))->toDateString();
    }

    /** @param  array{token: string, customer_id: int, amount: int, paid: int, started_on: string, description: ?string, notes: ?string}  $data */
    public function recordDebt(User $user, array $data): Credit
    {
        $this->guard($user);

        // The same form submitted twice is the same debt.
        if ($existing = Credit::where('client_token', $data['token'])->first()) {
            return $existing;
        }

        $customer = Customer::find($data['customer_id']) ?? $this->fail('customer_id', 'That customer was not found.');
        if ($data['amount'] <= 0) {
            $this->fail('amount', 'The amount owed must be above zero.');
        }
        if ($data['paid'] > $data['amount']) {
            $this->fail('paid', 'Already paid cannot be more than the amount owed.');
        }
        if ($data['started_on'] > $this->today($user->business_id)) {
            $this->fail('started_on', 'A debt cannot start in the future.');
        }

        try {
            $credit = Credit::create([
                'user_id' => $user->id,
                'customer_id' => $customer->id,
                'client_token' => $data['token'],
                'amount_owed' => $data['amount'],
                'amount_paid' => $data['paid'], // paid before it was written down: no money moves now
                'started_on' => $data['started_on'],
                'due_date' => Carbon::parse($data['started_on'])->addDays((int) $this->settings->get($user->business_id, 'credit_term_days'))->toDateString(),
                'description' => $data['description'],
                'notes' => $data['notes'],
                'status' => $data['paid'] === $data['amount'] ? 'closed' : 'open',
                'source' => Credit::DEBT,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            return Credit::where('client_token', $data['token'])->first() ?? throw $e;
        }

        ActivityLogger::log('create', 'Credit', "Recorded debt {$credit->reference()} of ".Money::format($data['amount'])." for {$customer->name} (not a sale)", $user);

        return $credit;
    }

    /** Owner only: correct a debt that was written down (never one that came from a sale). */
    public function amend(User $user, Credit $credit, array $data): void
    {
        abort_unless($user->isOwner() && $credit->isStandalone(), 403, 'Only the owner can change a debt.');

        DB::transaction(function () use ($user, $credit, $data) {
            $credit = Credit::whereKey($credit->id)->lockForUpdate()->firstOrFail();
            if ($data['amount'] <= 0 || $data['amount'] < $credit->amount_paid) {
                $this->fail('amount', $credit->amount_paid ? 'The amount cannot be below the '.Money::format($credit->amount_paid).' already paid.' : 'The amount owed must be above zero.');
            }
            if ($data['started_on'] > $this->today($user->business_id)) {
                $this->fail('started_on', 'A debt cannot start in the future.');
            }
            $before = $credit->amount_owed;
            $credit->update([
                'amount_owed' => $data['amount'],
                'started_on' => $data['started_on'],
                'due_date' => Carbon::parse($data['started_on'])->addDays((int) $this->settings->get($user->business_id, 'credit_term_days'))->toDateString(),
                'description' => $data['description'],
                'status' => $data['amount'] === $credit->amount_paid ? 'closed' : 'open',
            ]);
            ActivityLogger::log('update', 'Credit', "Changed debt {$credit->reference()} for {$credit->customer->name} from ".Money::format($before).' to '.Money::format($data['amount']), $user);
        });
    }

    /** Owner only: remove a written-down debt that nothing was ever paid against. */
    public function delete(User $user, Credit $credit): void
    {
        abort_unless($user->isOwner() && $credit->isStandalone(), 403, 'Only the owner can delete a debt.');
        if (CreditPayment::withTrashed()->where('credit_id', $credit->id)->exists()) {
            $this->fail('amount', 'A payment has been recorded on this debt, so it stays. You can change the amount instead.');
        }
        ActivityLogger::log('delete', 'Credit', "Deleted debt {$credit->reference()} of ".Money::format($credit->amount_owed)." for {$credit->customer->name}", $user);
        $credit->delete();
    }

    /** @param  array{token: string, amount: int, method: string, note: ?string, auth_code: ?string}  $data */
    public function pay(User $user, Credit $credit, array $data): CreditPayment
    {
        $this->guard($user);

        if ($existing = CreditPayment::withTrashed()->where('client_token', $data['token'])->first()) {
            return $existing;
        }
        if (! in_array($data['method'], $this->checkout->tenders($user->business_id), true)) {
            $this->fail('method', 'Choose an enabled payment method.');
        }
        if ($data['amount'] <= 0) {
            $this->fail('amount', 'The payment must be above zero.');
        }
        $this->checkOwed($credit, $data['amount']); // before spending a one-time code
        if ($this->codes->required($user, 'credit_payment') && ! $this->codes->verify($user, 'credit_payment', (string) ($data['auth_code'] ?? ''))) {
            $this->fail('auth_code', 'Enter a valid authorization code for this payment.');
        }

        return $this->book($user, $credit, $data);
    }

    /**
     * Money a salesman brought in, against the customers' orders, all or nothing.
     * The caller has checked that every one of these debts is on that salesman.
     *
     * @param  list<array{credit: Credit, method: string, amount: int}>  $rows
     */
    public function fromSalesman(User $user, Driver $driver, array $rows, string $token, ?string $code): void
    {
        abort_unless($user->hasPermission('registers.manage'), 403, 'Your role may not receive money from drivers.');
        foreach ($rows as $row) {
            if (! in_array($row['method'], $this->checkout->tenders($user->business_id), true)) {
                $this->fail('money', 'Choose an enabled payment method.');
            }
        }
        if ($this->codes->required($user, 'credit_payment') && ! $this->codes->verify($user, 'credit_payment', (string) $code)) {
            $this->fail('auth_code', 'Enter a valid authorization code for this payment.');
        }

        DB::transaction(function () use ($user, $driver, $rows, $token) {
            foreach ($rows as $i => $row) {
                $credit = $row['credit']->refresh();
                if ($row['amount'] > $credit->outstanding()) {
                    $this->fail('money', 'Only '.Money::format($credit->outstanding())." is still owed by {$credit->customer->name}.");
                }
                $this->book($user, $credit, ['token' => "{$token}-{$i}", 'amount' => $row['amount'], 'method' => $row['method'],
                    'note' => "From {$driver->name}"], $driver);
            }
        });
    }

    /** Owner only: take out a payment that was entered wrongly, so the right one can be recorded. */
    public function remove(User $user, CreditPayment $payment, string $reason): void
    {
        abort_unless($user->isOwner(), 403, 'Only the owner can correct a payment.');

        DB::transaction(function () use ($user, $payment, $reason) {
            $saleId = $payment->credit()->value('sale_id');
            $sale = $saleId ? Sale::whereKey($saleId)->lockForUpdate()->first() : null;
            $credit = Credit::whereKey($payment->credit_id)->lockForUpdate()->firstOrFail();
            $payment = CreditPayment::whereKey($payment->id)->lockForUpdate()->first();
            if (! $payment) {
                return; // pressed twice
            }
            if ($credit->status === 'cancelled' || ($sale && ($sale->status !== 'completed' || $sale->returns()->where('money_back', '>', 0)->exists()))) {
                $this->fail('payment', 'Money or the whole sale has since been returned, so this payment has to stay on record.');
            }

            $payment->update(['removed_by' => $user->id, 'removed_reason' => $reason]);
            $payment->delete();

            $credit->amount_paid -= $payment->amount;
            $credit->status = 'open';
            $credit->driver_id ??= $payment->driver_id;
            $credit->save();
            $sale?->update(['payment_status' => $credit->amount_paid + $sale->amount_paid > 0 ? 'partial' : 'unpaid']);

            // It went into the till when it was entered; take it out of the one open now.
            if ($this->settings->get($user->business_id, 'cash_register')) {
                Register::openFor($user, $sale?->store_id ?? $user->store()?->id)->entries()->create([
                    'sale_id' => $sale?->id,
                    'user_id' => $user->id,
                    'type' => 'debt_payment',
                    'method' => $payment->method,
                    'amount' => -$payment->amount,
                    'note' => "Correction on {$credit->reference()}",
                ]);
            }

            ActivityLogger::log('delete', 'Credit', 'Removed a wrong payment of '.Money::format($payment->amount)." by {$payment->method} on {$credit->reference()}. Reason: {$reason}", $user);
        });
    }

    private function book(User $user, Credit $credit, array $data, ?Driver $driver = null): CreditPayment
    {
        try {
            return DB::transaction(function () use ($user, $credit, $data, $driver) {
                // Same order as returns and refunds (sale, then debt), so they cannot cross each other.
                $sale = $credit->sale_id ? Sale::whereKey($credit->sale_id)->lockForUpdate()->first() : null;
                $credit = Credit::whereKey($credit->id)->lockForUpdate()->firstOrFail();
                $this->checkOwed($credit, $data['amount']);

                $payment = $credit->payments()->create([
                    'user_id' => $user->id,
                    'driver_id' => $driver?->id,
                    'client_token' => $data['token'],
                    'amount' => $data['amount'],
                    'method' => $data['method'],
                    'note' => $data['note'],
                    'paid_at' => now(),
                ]);

                $credit->amount_paid += $data['amount'];
                if ($credit->outstanding() === 0) {
                    $credit->status = 'closed';
                }
                $credit->save();
                $sale?->update(['payment_status' => $credit->outstanding() === 0 ? 'paid' : 'partial']);

                $credit->setRelation('sale', $sale);
                $who = $credit->customer->name;
                if ($this->settings->get($user->business_id, 'cash_register')) {
                    $register = Register::openFor($user, $sale?->store_id ?? $user->store()?->id);
                    $register->entries()->create([
                        'sale_id' => $sale?->id,
                        'user_id' => $user->id,
                        'type' => 'debt_payment',
                        'method' => $data['method'],
                        'amount' => $data['amount'],
                        'note' => "{$credit->reference()} · {$who}".($driver ? " · from {$driver->name}" : ''),
                    ]);
                }

                ActivityLogger::log('payment', 'Credit', Money::format($data['amount'])." received by {$data['method']} on {$credit->reference()} from {$who}; "
                    .Money::format($credit->outstanding()).' still owed', $user);

                return $payment;
            });
        } catch (UniqueConstraintViolationException $e) {
            return CreditPayment::withTrashed()->where('client_token', $data['token'])->first() ?? throw $e;
        }
    }

    private function checkOwed(Credit $credit, int $amount): void
    {
        if ($credit->outstanding() === 0) {
            $this->fail('amount', 'Nothing is owed on this any more.');
        }
        if ($amount > $credit->outstanding()) {
            $this->fail('amount', 'Only '.Money::format($credit->outstanding()).' is still owed.');
        }
    }

    private function guard(User $user): void
    {
        abort_unless($user->hasPermission('credits.manage_payments') || $user->hasPermission('customers.pay_credit'), 403, 'Your role does not have permission to record debts or payments.');
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
