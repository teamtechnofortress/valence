<?php

namespace App\Services;

use App\Models\Register;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cash Register (spec Sections 8 and 21).
 * Expected = opening float + cash sales + cash debt payments − cash refunds + cash paid in − cash paid out.
 * Variance = counted − expected. What is counted becomes the next opening float.
 * One drawer per store. Closing is blind: nothing here reveals Expected before the count is saved.
 */
class CashRegister
{
    private const CASH = 'Cash';

    public function __construct(private Settings $settings) {}

    public function enabled(int $businessId): bool
    {
        return (bool) $this->settings->get($businessId, 'cash_register');
    }

    public function summary(Register $register): array
    {
        $entries = $register->entries()->with(['sale', 'user'])->orderByDesc('id')->get();
        $cash = $entries->where('method', self::CASH);
        $sum = fn ($rows, string $type) => (int) $rows->where('type', $type)->sum('amount');

        return [
            'entries' => $entries,
            'cashSales' => $sum($cash, 'sale'),
            'cashDebts' => $sum($cash, 'debt_payment'),
            'cashRefunds' => -$sum($cash, 'refund'),
            'paidIn' => $sum($cash, 'paid_in'),
            'paidOut' => -$sum($cash, 'paid_out'),
            'expected' => (int) $register->opening_float + (int) $cash->sum('amount'),
            'totalSales' => $sum($entries, 'sale'),
            'methods' => $entries->whereIn('type', ['sale', 'debt_payment', 'refund'])->groupBy('method')->map(fn ($rows, $method) => [
                'method' => $method,
                'sales' => $sum($rows, 'sale'),
                'debts' => $sum($rows, 'debt_payment'),
                'refunds' => -$sum($rows, 'refund'),
                'net' => (int) $rows->sum('amount'),
            ])->sortByDesc('sales')->values(),
        ];
    }

    /** @param  ?int  $float  used only the first time; afterwards the last count is carried over */
    public function open(User $user, ?int $float): Register
    {
        $this->guard($user);
        $storeId = $user->store()?->id;

        return DB::transaction(function () use ($user, $storeId, $float) {
            Register::lock($storeId);
            if (Register::where('status', 'open')->where('store_id', $storeId)->lockForUpdate()->exists()) {
                $this->fail('register', 'A register is already open.');
            }
            if (! Register::lastClosed($storeId) && $float === null) {
                $this->fail('opening_float', 'This is the first day. Enter the cash you are starting with.');
            }

            $register = Register::openFor($user, $storeId);
            if ($register->opening_float === null) {
                $register->update(['opening_float' => $float]);
            }
            ActivityLogger::log('open', 'Register', 'Opened the register with '.Money::format($register->opening_float), $user);

            return $register;
        });
    }

    /** First day only: a register opened by a sale before anyone typed the float. Set once. */
    public function setFloat(User $user, Register $register, int $float): void
    {
        $this->change($user, $register, function (Register $register) use ($user, $float) {
            if ($register->opening_float !== null) {
                $this->fail('opening_float', 'The opening float is already set and cannot be changed.');
            }
            $register->update(['opening_float' => $float]);
            ActivityLogger::log('open', 'Register', 'Entered the opening float '.Money::format($float), $user);
        });
    }

    public function move(User $user, Register $register, string $type, int $amount, string $note): void
    {
        $this->change($user, $register, function (Register $register) use ($user, $type, $amount, $note) {
            $register->entries()->create([
                'user_id' => $user->id,
                'type' => $type,
                'method' => self::CASH,
                'amount' => $type === 'paid_out' ? -$amount : $amount,
                'note' => $note,
            ]);
            $word = $type === 'paid_out' ? 'out' : 'in';
            ActivityLogger::log("cash {$word}", 'Register', Money::format($amount)." paid {$word}: {$note}", $user);
        });
    }

    public function close(User $user, Register $register, int $counted): void
    {
        $this->change($user, $register, function (Register $register) use ($user, $counted) {
            if ($register->opening_float === null) {
                $this->fail('counted', 'Enter the opening float before closing.');
            }
            $expected = $this->summary($register)['expected'];
            $register->update([
                'status' => 'closed',
                'closed_by' => $user->id,
                'closed_at' => now(),
                'expected' => $expected,
                'counted' => $counted,
                'variance' => $counted - $expected,
            ]);
            ActivityLogger::log('close', 'Register', 'Closed the register: expected '.Money::format($expected)
                .', counted '.Money::format($counted).', variance '.Money::format($counted - $expected), $user);
        });
    }

    /** Run a change against a register that is certainly still open. */
    private function change(User $user, Register $register, callable $apply): void
    {
        $this->guard($user);

        DB::transaction(function () use ($register, $apply) {
            Register::lock($register->store_id);
            $fresh = Register::whereKey($register->id)->lockForUpdate()->firstOrFail();
            if ($fresh->status !== 'open') {
                $this->fail('register', 'This register has already been closed.');
            }
            $apply($fresh);
        });
    }

    private function guard(User $user): void
    {
        abort_unless($user->hasPermission('registers.manage'), 403, 'Your role does not have permission to manage the register.');
        abort_unless($this->enabled($user->business_id), 403, 'The cash register is switched off in Settings.');
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
