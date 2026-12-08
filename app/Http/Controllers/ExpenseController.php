<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Services\Checkout;
use App\Services\Expenses;
use App\Support\Csv;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Expenses — /expenses (spec Section 12). */
class ExpenseController extends Controller
{
    public function __construct(private Expenses $expenses) {}

    public function index(Request $request)
    {
        $filters = collect(['category', 'from', 'to'])->mapWithKeys(fn ($k) => [$k => $request->query($k)])
            ->filter(fn ($v) => is_string($v) && trim($v) !== '')->all();
        $validator = Validator::make($filters, [
            'category' => [Rule::in(Expense::CATEGORIES)],
            'from' => ['date_format:Y-m-d'],
            'to' => ['date_format:Y-m-d'],
        ]);
        if ($validator->fails()) {
            return redirect()->route('expenses.index')->withErrors($validator);
        }

        $args = [$filters['from'] ?? null, $filters['to'] ?? null, $filters['category'] ?? null];
        $byCategory = $this->expenses->byCategory(...$args);
        $total = $byCategory->sum('total');
        $records = $byCategory->sum('records');
        $month = Carbon::parse($this->expenses->today($request->user()->business_id));

        return view('expenses.index', [
            'expenses' => $this->expenses->query(...$args)->with('user')->orderByDesc('expense_date')->orderByDesc('id')->paginate(25)->withQueryString(),
            'filters' => $filters,
            'byCategory' => $byCategory,
            'stats' => [
                'total' => $total,
                'month' => (int) $this->expenses->query($month->copy()->startOfMonth()->toDateString(), $month->copy()->endOfMonth()->toDateString())->sum('amount'),
                'records' => $records,
                'average' => $records ? intdiv($total + intdiv($records, 2), $records) : 0,
            ],
        ]);
    }

    public function create(Request $request)
    {
        return $this->form($request, new Expense);
    }

    public function edit(Request $request, Expense $expense)
    {
        return $this->form($request, $expense);
    }

    public function store(Request $request)
    {
        $expense = $this->expenses->record($request->user(), $this->validated($request) + $request->validate(['token' => ['required', 'string', 'max:40']]));

        return redirect()->route('expenses.index')->with('success', "{$expense->category} expense of ".money($expense->amount).' saved.');
    }

    public function update(Request $request, Expense $expense)
    {
        $this->expenses->update($request->user(), $expense, $this->validated($request));

        return redirect()->route('expenses.index')->with('success', 'Expense updated.');
    }

    public function destroy(Request $request, Expense $expense)
    {
        $this->expenses->delete($request->user(), $expense);

        return redirect()->route('expenses.index')->with('success', 'Expense deleted.');
    }

    public function template()
    {
        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');
            fputcsv($out, Expenses::COLUMNS, escape: '');
            fclose($out);
        }, 'expenses-template.csv', ['Content-Type' => 'text/csv']);
    }

    public function import(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:5120']]);
        [$header, $records] = Csv::read($request->file('file')->getRealPath());
        $result = $this->expenses->import($request->user(), $header, $records);
        if ($result['problems']) {
            return back()->withErrors(['file' => array_merge(['Nothing was imported. Fix these and upload again:'], array_slice($result['problems'], 0, 20))]);
        }

        return redirect()->route('expenses.index')->with('success', "Imported {$result['added']} expense(s)."
            .($result['skipped'] ? " Skipped {$result['skipped']} already on file." : ''));
    }

    private function form(Request $request, Expense $expense)
    {
        return view('expenses.form', [
            'expense' => $expense,
            'today' => $this->expenses->today($request->user()->business_id),
            'token' => (string) Str::uuid(),
            'methods' => array_values(array_unique(array_filter([...app(Checkout::class)->payOutMethods($request->user()->business_id), $expense->method]))),
        ]);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'category' => ['required', Rule::in(Expense::CATEGORIES)],
            'amount' => ['required', 'string', 'max:20'],
            'method' => ['required', 'string', 'max:100'],
            'expense_date' => ['required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:1000'],
            'reference' => ['nullable', 'string', 'max:100'],
        ], [], ['method' => 'paid by', 'expense_date' => 'date', 'reference' => 'receipt reference']) + ['note' => null, 'reference' => null];
    }
}
