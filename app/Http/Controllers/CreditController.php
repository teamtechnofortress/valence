<?php

namespace App\Http\Controllers;

use App\Models\Credit;
use App\Models\CreditPayment;
use App\Models\Customer;
use App\Services\AuthorizationCodes;
use App\Services\Checkout;
use App\Services\Credits;
use App\Services\Settings;
use App\Support\Csv;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Credit Sales & Debts — /credits (spec Section 8). */
class CreditController extends Controller
{
    private const STATUSES = ['unpaid' => 'Nothing paid', 'part' => 'Part paid', 'overdue' => 'Overdue', 'settled' => 'Settled', 'cancelled' => 'Cancelled'];

    public function __construct(private Credits $credits, private Checkout $checkout, private Settings $settings) {}

    public function index(Request $request)
    {
        $filters = collect(['q', 'status', 'from', 'to', 'min', 'max', 'owing'])->mapWithKeys(fn ($k) => [$k => $request->query($k)])
            ->filter(fn ($v) => is_string($v) && trim($v) !== '')->all();
        $validator = Validator::make($filters, [
            'q' => ['string', 'max:100'],
            'status' => ['in:'.implode(',', array_keys(self::STATUSES))],
            'from' => ['date_format:Y-m-d'],
            'to' => ['date_format:Y-m-d'],
            'min' => ['regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'max' => ['regex:/^\d{1,12}(\.\d{1,2})?$/'],
        ]);
        if ($validator->fails()) {
            return redirect()->route('credits.index')->withErrors($validator);
        }

        $today = $this->credits->today($request->user()->business_id);
        $left = Credit::OUTSTANDING_SQL;

        $list = Credit::with(['customer', 'sale'])
            ->when($filters['q'] ?? null, function (Builder $q, string $term) {
                $q->where(fn (Builder $w) => $w
                    ->whereHas('customer', fn ($c) => $c->search($term))
                    ->orWhereHas('sale', fn ($s) => $s->where('number', 'like', "%{$term}%"))
                    ->orWhere('description', 'like', "%{$term}%")
                    ->when(preg_match('/^DEBT-0*(\d+)$/i', trim($term), $m), fn ($w) => $w->orWhere(fn ($d) => $d->whereNull('sale_id')->where('id', (int) $m[1]))));
            })
            ->when($filters['from'] ?? null, fn (Builder $q, $d) => $q->whereDate('started_on', '>=', $d))
            ->when($filters['to'] ?? null, fn (Builder $q, $d) => $q->whereDate('started_on', '<=', $d))
            ->when($filters['min'] ?? null, fn (Builder $q, $v) => $q->where('amount_owed', '>=', Money::parse($v)))
            ->when($filters['max'] ?? null, fn (Builder $q, $v) => $q->where('amount_owed', '<=', Money::parse($v)))
            ->when($filters['owing'] ?? null, fn (Builder $q) => $q->owing())
            ->when($filters['status'] ?? null, fn (Builder $q, $status) => match ($status) {
                'unpaid' => $q->owing()->where('amount_paid', 0),
                'part' => $q->owing()->where('amount_paid', '>', 0),
                'overdue' => $q->owing()->whereDate('due_date', '<', $today),
                'settled' => $q->where('status', '!=', 'cancelled')->whereRaw("{$left} <= 0"),
                'cancelled' => $q->where('status', 'cancelled'),
            })
            ->orderByDesc('started_on')->orderByDesc('id')
            ->paginate(25)->withQueryString();

        $sales = fn () => Credit::whereNotNull('sale_id')->where('status', '!=', 'cancelled');
        $owed = fn (Builder $q) => (int) $q->sum(DB::raw($left));

        return view('credits.index', [
            'credits' => $list,
            'filters' => $filters,
            'statuses' => self::STATUSES,
            'today' => $today,
            'cards' => [
                'total' => (int) $sales()->sum('amount_owed'),
                'outstanding' => $owed(Credit::owing()->whereNotNull('sale_id')),
                'collected' => (int) $sales()->sum('amount_paid'),
                'returned' => (int) $sales()->sum('amount_returned'),
                'debts' => $owed(Credit::owing()->whereNull('sale_id')),
                'debtCount' => Credit::owing()->whereNull('sale_id')->count(),
                'owed' => $owed(Credit::owing()),
                'overdue' => $owed(Credit::owing()->whereDate('due_date', '<', $today)),
                'dueToday' => $owed(Credit::owing()->whereDate('due_date', $today)),
            ],
        ]);
    }

    public function show(Request $request, Credit $credit, AuthorizationCodes $codes)
    {
        return view('credits.show', [
            'credit' => $credit->load(['customer', 'sale.payments', 'payments.user']),
            'today' => $this->credits->today($request->user()->business_id),
            'tenders' => $this->checkout->tenders($request->user()->business_id),
            'needsCode' => $codes->required($request->user(), 'credit_payment'),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function create(Request $request)
    {
        return view('credits.create', [
            'customers' => Customer::orderBy('name')->get(['id', 'name', 'phone', 'type']),
            'today' => $this->credits->today($request->user()->business_id),
            'term' => (int) $this->settings->get($request->user()->business_id, 'credit_term_days'),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request)
    {
        $v = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'customer_id' => ['required', 'integer'],
            'started_on' => ['required', 'date_format:Y-m-d'],
            'description' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], ['customer_id.required' => 'Choose who owes the money.']);

        $credit = $this->credits->recordDebt($request->user(), [
            'token' => $v['token'],
            'customer_id' => (int) $v['customer_id'],
            'amount' => $this->amount($request, 'amount'),
            'paid' => trim((string) $request->input('paid')) === '' ? 0 : $this->amount($request, 'paid'),
            'started_on' => $v['started_on'],
            'description' => $v['description'] ?? null,
            'notes' => $v['notes'] ?? null,
        ]);

        return redirect()->route('credits.show', $credit)->with('success', "{$credit->reference()} saved.");
    }

    public function update(Request $request, Credit $credit)
    {
        $v = $request->validate([
            'started_on' => ['required', 'date_format:Y-m-d'],
            'description' => ['nullable', 'string', 'max:255'],
        ]) + ['description' => null];
        $this->credits->amend($request->user(), $credit, $v + ['amount' => $this->amount($request, 'amount')]);

        return redirect()->route('credits.show', $credit)->with('success', "{$credit->reference()} updated.");
    }

    public function destroy(Request $request, Credit $credit)
    {
        $this->credits->delete($request->user(), $credit);

        return redirect()->route('credits.index')->with('success', 'Debt deleted.');
    }

    public function pay(Request $request, Credit $credit)
    {
        $v = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'method' => ['required', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:255'],
            'auth_code' => ['nullable', 'string', 'max:10'],
        ]);

        $this->credits->pay($request->user(), $credit, [
            'token' => $v['token'],
            'amount' => $this->amount($request, 'amount'),
            'method' => $v['method'],
            'note' => $v['note'] ?? null,
            'auth_code' => $v['auth_code'] ?? null,
        ]);

        $credit->refresh();
        $message = $credit->outstanding() === 0
            ? 'Payment recorded — this '.($credit->isStandalone() ? 'debt' : 'sale').' is settled in full'
            : 'Payment recorded. '.money($credit->outstanding()).' still owed.';

        return redirect()->route('credits.show', $credit)->with('success', $message);
    }

    /** Owner only: a payment entered wrongly comes off the record, and the right one is entered again. */
    public function removePayment(Request $request, CreditPayment $payment)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']], ['reason.required' => 'Say what was wrong with the payment.']);
        $this->credits->remove($request->user(), $payment, $data['reason']);

        return redirect()->route('credits.show', $payment->credit_id)->with('success', 'Payment removed. Record the correct one if money was received.');
    }

    public function sendCode(Request $request, AuthorizationCodes $codes)
    {
        $codes->issue($request->user(), 'credit_payment');

        return back()->with('success', 'Code emailed. It works for 15 minutes.');
    }

    /** Everyone who owes something, one row each, most owed first. */
    public function debtors(Request $request)
    {
        $today = $this->credits->today($request->user()->business_id);

        $rows = Credit::owing()->with('customer')->get()->groupBy('customer_id')
            ->map(function ($debts) use ($today) {
                $customer = $debts->first()->customer;
                $late = $debts->filter(fn (Credit $c) => $c->due_date->toDateString() < $today);
                $sum = fn ($set) => $set->sum(fn (Credit $c) => $c->outstanding());

                return [
                    'total' => $sum($debts),
                    'cells' => [
                        Csv::safe($customer->name),
                        Customer::TYPES[$customer->type],
                        $customer->code,
                        Csv::safe($customer->phone), // +234… would otherwise be read as a sum
                        Money::toInput($sum($debts->reject->isStandalone())),
                        Money::toInput($sum($debts->filter->isStandalone())),
                        Money::toInput($sum($debts)),
                        Money::toInput($sum($late)),
                        $debts->min(fn (Credit $c) => $c->due_date->toDateString()),
                    ],
                ];
            })->sortByDesc('total')->values();

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel reads names correctly
            fputcsv($out, ['Name', 'Type', 'Customer ID', 'Phone', 'Owed on Sales', 'Other Debts', 'Total Owed', 'Overdue', 'Earliest Due Date'], escape: '');
            foreach ($rows as $row) {
                fputcsv($out, $row['cells'], escape: '');
            }
            fclose($out);
        }, 'debtors-'.$today.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function amount(Request $request, string $field): int
    {
        return Money::fromInput($request->input($field))
            ?? throw ValidationException::withMessages([$field => 'Enter an amount in naira, for example 4500 or 4500.50.']);
    }
}
