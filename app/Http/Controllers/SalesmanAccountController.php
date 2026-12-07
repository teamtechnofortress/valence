<?php

namespace App\Http\Controllers;

use App\Models\Driver;
use App\Services\AuthorizationCodes;
use App\Services\Checkout;
use App\Services\SalesmanAccounts;
use App\Services\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** Salesman Accounts: where the cashier settles with each salesman. */
class SalesmanAccountController extends Controller
{
    /** The ways the client's salesmen are paid. */
    private const METHODS = ['Cash', 'Card', 'Bank Transfer'];

    public function __construct(private SalesmanAccounts $accounts, private Settings $settings) {}

    public function index(Request $request)
    {
        $date = $this->date($request);
        $rows = Driver::orderBy('name')->get()->map(fn (Driver $driver) => [
            'driver' => $driver,
            'waiting' => $this->accounts->waiting($driver)->count(),
            'owed' => $this->accounts->onAccount($driver),
        ] + $this->accounts->day($driver, $date))
            // A salesman who has left still shows while money is on their account.
            ->filter(fn ($r) => $r['driver']->is_active || $r['owed'] > 0);

        return view('accounts.index', ['rows' => $rows, 'date' => $date]);
    }

    public function show(Request $request, Driver $driver, Checkout $checkout, AuthorizationCodes $codes)
    {
        $date = $this->date($request);
        $tenders = $checkout->tenders($request->user()->business_id);

        return view('accounts.show', [
            'driver' => $driver,
            'date' => $date,
            'isToday' => $date === $this->today($request),
            'unpaid' => $this->accounts->unpaid($driver),
            'waiting' => $this->accounts->waiting($driver),
            'owed' => $this->accounts->onAccount($driver),
            'tenders' => array_values(array_intersect(self::METHODS, $tenders)) ?: $tenders,
            'needsCode' => $codes->required($request->user(), 'credit_payment'),
            'token' => (string) Str::uuid(),
        ] + $this->accounts->day($driver, $date));
    }

    public function receive(Request $request, Driver $driver)
    {
        $data = $request->validate([
            'money' => ['required', 'array', 'max:500'],
            'token' => ['required', 'string', 'max:40'],
            'auth_code' => ['nullable', 'string', 'max:10'],
        ]);
        $total = $this->accounts->receive($request->user(), $driver, $data['money'], $data['token'], $data['auth_code'] ?? null);

        return redirect()->route('accounts.show', $driver)->with('success', $total ? money($total)." received from {$driver->name}." : 'Already recorded.');
    }

    public function sendCode(Request $request, Driver $driver, AuthorizationCodes $codes)
    {
        $codes->issue($request->user(), 'credit_payment');

        return redirect()->route('accounts.show', $driver)->withInput()->with('success', 'Code emailed. It works for 15 minutes.');
    }

    private function today(Request $request): string
    {
        return Carbon::now($this->settings->get($request->user()->business_id, 'timezone'))->toDateString();
    }

    private function date(Request $request): string
    {
        $date = $request->query('date');

        return is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && strtotime($date) ? $date : $this->today($request);
    }
}
