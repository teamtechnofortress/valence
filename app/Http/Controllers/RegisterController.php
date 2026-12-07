<?php

namespace App\Http\Controllers;

use App\Models\Register;
use App\Services\CashRegister;
use App\Services\Settings;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Cash Register — /registers (spec Section 8).
 * While a register is open, Expected cash and the cash totals are for supervisors only
 * (reports.view: owner and manager). Showing them to whoever counts would undo the blind close.
 */
class RegisterController extends Controller
{
    public function __construct(private CashRegister $cash, private Settings $settings) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $storeId = $user->store()?->id;
        $register = Register::with('openedBy')->where('status', 'open')->where('store_id', $storeId)->latest('id')->first();
        $zone = $this->settings->get($user->business_id, 'timezone');
        $supervisor = $user->hasPermission('reports.view');
        $summary = $register ? $this->cash->summary($register) : null;

        return view('registers.index', [
            'enabled' => $this->cash->enabled($user->business_id),
            'register' => $register,
            'entries' => $summary['entries'] ?? collect(),
            // Withheld here, not just hidden on the page.
            'summary' => $supervisor ? $summary : null,
            'last' => Register::where('status', 'closed')->where('store_id', $storeId)->latest('id')->first(),
            'stale' => $register && $register->opened_at->copy()->setTimezone($zone)->toDateString() < Carbon::now($zone)->toDateString(),
        ]);
    }

    public function open(Request $request)
    {
        $float = trim((string) $request->input('opening_float')) === '' ? null : $this->amount($request, 'opening_float');
        $this->cash->open($request->user(), $float);

        return redirect()->route('registers.index')->with('success', 'Register opened.');
    }

    public function float(Request $request, Register $register)
    {
        $this->cash->setFloat($request->user(), $register, $this->amount($request, 'opening_float'));

        return redirect()->route('registers.index')->with('success', 'Opening float saved.');
    }

    public function move(Request $request, Register $register)
    {
        $v = $request->validate([
            'type' => ['required', 'in:paid_in,paid_out'],
            'note' => ['required', 'string', 'max:200'],
        ], ['note.required' => 'Say what the cash is for.']);

        $this->cash->move($request->user(), $register, $v['type'], $this->amount($request, 'amount', false), $v['note']);

        return redirect()->route('registers.index')->with('success', $v['type'] === 'paid_in' ? 'Cash paid in recorded.' : 'Cash paid out recorded.');
    }

    /** The blind count: this page is given nothing it could reveal. */
    public function closeForm(Register $register)
    {
        if ($register->status !== 'open') {
            return redirect()->route('registers.show', $register);
        }
        if ($register->opening_float === null) {
            return redirect()->route('registers.index')->withErrors(['opening_float' => 'Enter the opening float before closing.']);
        }

        return view('registers.close', ['register' => $register]);
    }

    public function close(Request $request, Register $register)
    {
        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => 'Tick the box to confirm the count.']);
        $this->cash->close($request->user(), $register, $this->amount($request, 'counted'));

        return redirect()->route('registers.show', $register)->with('success', 'Register closed.');
    }

    public function history()
    {
        return view('registers.history', [
            'registers' => Register::with(['openedBy', 'closedBy', 'store'])
                ->withSum(['entries as total_sales' => fn ($q) => $q->where('type', 'sale')], 'amount')
                ->orderByDesc('id')->paginate(25),
        ]);
    }

    public function show(Register $register)
    {
        // An open register has no report yet: its Expected must not be readable by guessing the address.
        if ($register->status !== 'closed') {
            return redirect()->route('registers.index');
        }

        return view('registers.show', [
            'register' => $register->load(['openedBy', 'closedBy', 'store']),
            'summary' => $this->cash->summary($register),
        ]);
    }

    private function amount(Request $request, string $field, bool $zeroAllowed = true): int
    {
        $amount = Money::fromInput($request->input($field));
        if ($amount === null || (! $zeroAllowed && $amount === 0)) {
            throw ValidationException::withMessages([$field => 'Enter an amount in naira, for example 4500 or 4500.50.']);
        }

        return $amount;
    }
}
