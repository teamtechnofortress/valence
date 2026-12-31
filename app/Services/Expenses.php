<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\Register;
use App\Models\RegisterEntry;
use App\Models\User;
use App\Support\Csv;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Expenses (spec Section 12). byCategory() is the one set of figures for the screen and,
 * later, the Expenses and Profit & Loss reports.
 */
class Expenses
{
    public const COLUMNS = ['Date', 'Category', 'Amount', 'Paid by', 'Note', 'Reference'];

    public function __construct(private Settings $settings, private Checkout $checkout) {}

    public function today(int $businessId): string
    {
        return Carbon::now($this->settings->get($businessId, 'timezone'))->toDateString();
    }

    /** What counts: approved expenses only. Reports, the dashboard and the day summary all come through here. */
    public function query(?string $from = null, ?string $to = null, ?string $category = null): Builder
    {
        return $this->listing($from, $to, $category)->approved();
    }

    /** Every expense, whatever its status, for the Expenses page. */
    public function listing(?string $from = null, ?string $to = null, ?string $category = null): Builder
    {
        return Expense::query()
            ->when($from, fn (Builder $q) => $q->whereDate('expense_date', '>=', $from))
            ->when($to, fn (Builder $q) => $q->whereDate('expense_date', '<=', $to))
            ->when($category, fn (Builder $q) => $q->where('category', $category));
    }

    /** @return Collection<int, object{category: string, records: int, total: int}> biggest first */
    public function byCategory(?string $from = null, ?string $to = null, ?string $category = null): Collection
    {
        return $this->query($from, $to, $category)->toBase()
            ->selectRaw('category, COUNT(*) as records, SUM(amount) as total')
            ->groupBy('category')->orderByDesc('total')->orderBy('category')->get()
            ->map(fn ($row) => (object) ['category' => $row->category, 'records' => (int) $row->records, 'total' => (int) $row->total]);
    }

    /** @param  array{token: string, category: string, amount: string, method: string, expense_date: string, note: ?string, reference: ?string}  $data */
    public function record(User $user, array $data): Expense
    {
        if ($existing = Expense::withTrashed()->where('client_token', $data['token'])->first()) {
            return $existing; // the same form pressed twice
        }
        $values = $this->values($user, $data);

        try {
            return DB::transaction(function () use ($user, $data, $values) {
                $expense = Expense::create($values + $this->decision($user) + ['store_id' => $user->store()?->id, 'user_id' => $user->id, 'client_token' => $data['token']]);
                $this->drawer($user, $expense, $this->datedToday($expense));
                ActivityLogger::log('create', 'Expenses', 'Recorded '.$this->describe($expense).($expense->isApproved() ? '' : ' (waiting for the Owner to approve)'), $user);

                return $expense;
            });
        } catch (UniqueConstraintViolationException $e) {
            return Expense::where('client_token', $data['token'])->first() ?? throw $e;
        }
    }

    public function update(User $user, Expense $expense, array $data): void
    {
        $before = $this->describe($expense);
        $paidBy = $expense->method;
        $values = $this->values($user, $data, $paidBy);

        DB::transaction(function () use ($user, $expense, $values, $before, $paidBy) {
            // Anyone but the Owner changing an expense sends it back for approval, so an approved figure cannot be edited quietly.
            $expense->update($values + ($user->isOwner() ? [] : ['status' => 'pending', 'decided_by' => null, 'decided_at' => null]));
            if ($expense->wasChanged()) {
                $this->drawer($user, $expense, $paidBy !== 'Cash' && $this->datedToday($expense));
                ActivityLogger::log('update', 'Expenses', "Changed {$before} to ".$this->describe($expense), $user);
            }
        });
    }

    /** @return array{status: string, decided_by: ?int, decided_at: ?Carbon} the Owner's own expenses need no approval */
    private function decision(User $user): array
    {
        return $user->isOwner() ? ['status' => 'approved', 'decided_by' => $user->id, 'decided_at' => now()] : ['status' => 'pending', 'decided_by' => null, 'decided_at' => null];
    }

    /** Only the Owner decides. An approved cash expense leaves the cash register now. */
    public function decide(User $user, Expense $expense, bool $approve): void
    {
        abort_unless($user->isOwner(), 403, 'Only the Owner can approve or reject expenses.');
        if ($expense->status !== 'pending') {
            $this->fail('expense', 'This expense was already '.strtolower(Expense::STATUSES[$expense->status]).'.');
        }

        DB::transaction(function () use ($user, $expense, $approve) {
            $expense->update(['status' => $approve ? 'approved' : 'rejected', 'decided_by' => $user->id, 'decided_at' => now()]);
            $this->drawer($user, $expense, $approve);
            ActivityLogger::log($approve ? 'approve' : 'reject', 'Expenses', ($approve ? 'Approved ' : 'Rejected ').$this->describe($expense), $user);
        });
    }

    public function delete(User $user, Expense $expense): void
    {
        DB::transaction(function () use ($user, $expense) {
            $expense->delete();
            $this->drawer($user, $expense, false);
            ActivityLogger::log('delete', 'Expenses', 'Deleted '.$this->describe($expense), $user);
        });
    }

    /**
     * All or nothing. A row that is already on file (same date, category, amount, note and
     * reference) is left out, so uploading a file twice does not spend the money twice.
     *
     * @return array{added: int, skipped: int, problems: string[]}
     */
    public function import(User $user, array $header, array $records): array
    {
        if (array_diff(['date', 'category', 'amount'], $header) || $records === []) {
            return ['added' => 0, 'skipped' => 0, 'problems' => ['The file needs Date, Category and Amount columns and at least one row. Download the template and try again.']];
        }
        $monthFirst = $this->settings->get($user->business_id, 'date_format') === 'MM/DD/YYYY';
        $today = $this->today($user->business_id);
        $categories = array_combine(array_map('mb_strtolower', Expense::CATEGORIES), Expense::CATEGORIES);
        $tenders = $this->checkout->payOutMethods($user->business_id);
        $methods = array_combine(array_map('mb_strtolower', $tenders), $tenders);
        $rows = $problems = [];

        foreach ($records as $record) {
            $cell = fn (string $key) => Csv::unsafe($record[$key] ?? '');
            $date = Csv::date($cell('date'), $monthFirst);
            $category = $categories[mb_strtolower($cell('category'))] ?? null;
            $amount = Money::fromInput($cell('amount'));
            $method = $methods[mb_strtolower($cell('paid by'))] ?? null;
            $wrong = match (true) {
                $date === null => 'Date is not a valid date.',
                $date > $today => 'An expense cannot be dated in the future.',
                $category === null => 'Category must be one of: '.implode(', ', Expense::CATEGORIES).'.',
                ! $amount => 'Amount must be a number above zero.',
                $cell('paid by') !== '' && $method === null => 'Paid by must be one of: '.implode(', ', $tenders).'.',
                mb_strlen($cell('note')) > 1000 => 'Note is longer than 1000 characters.',
                mb_strlen($cell('reference')) > 100 => 'Reference is longer than 100 characters.',
                default => null,
            };
            if ($wrong) {
                $problems[] = "Row {$record['_line']}: {$wrong}";

                continue;
            }
            $rows[] = ['expense_date' => $date, 'category' => $category, 'amount' => $amount, 'method' => $method,
                'note' => $cell('note') ?: null, 'reference' => $cell('reference') ?: null];
        }
        if ($problems) {
            return ['added' => 0, 'skipped' => 0, 'problems' => $problems];
        }

        $added = $skipped = 0;
        DB::transaction(function () use ($user, $rows, &$added, &$skipped) {
            $key = fn (array $r) => json_encode([$r['expense_date'], $r['category'], $r['amount'], $r['note'], $r['reference']]);
            $dates = array_column($rows, 'expense_date');
            $onFile = $this->query(min($dates), max($dates))->get()
                ->countBy(fn (Expense $e) => $key(['expense_date' => $e->expense_date->toDateString()] + $e->only('category', 'amount', 'note', 'reference')))
                ->all();

            foreach ($rows as $row) {
                if (($onFile[$key($row)] ?? 0) > 0) {
                    $onFile[$key($row)]--;
                    $skipped++;

                    continue;
                }
                Expense::create($row + $this->decision($user) + ['store_id' => $user->store()?->id, 'user_id' => $user->id, 'client_token' => 'imp-'.Str::uuid()]);
                $added++;
            }
        });
        ActivityLogger::log('create', 'Expenses', "Imported {$added} expense(s) from Excel, skipped {$skipped} already on file", $user);

        return ['added' => $added, 'skipped' => $skipped, 'problems' => []];
    }

    private function datedToday(Expense $expense): bool
    {
        return $expense->expense_date->toDateString() === $this->today($expense->business_id);
    }

    /**
     * Cash spent comes out of the cash register. Later changes post only the difference, so a closed
     * register is never rewritten. A back-dated or imported expense is history and moves nothing.
     *
     * @param  bool  $start  whether an expense not yet on the register may go on it now
     */
    private function drawer(User $user, Expense $expense, bool $start): void
    {
        if (! $this->settings->get($user->business_id, 'cash_register')) {
            return;
        }
        Register::lock($expense->store_id);
        $posted = RegisterEntry::where('expense_id', $expense->id);
        if (! $start && ! $posted->exists()) {
            return;
        }
        $due = ! $expense->trashed() && $expense->isApproved() && $expense->method === 'Cash' ? -$expense->amount : 0;
        $change = $due - (int) $posted->sum('amount');
        if ($change === 0) {
            return;
        }
        Register::openFor($user, $expense->store_id)->entries()->create([
            'expense_id' => $expense->id,
            'user_id' => $user->id,
            'type' => $change < 0 ? 'paid_out' : 'paid_in',
            'method' => 'Cash',
            'amount' => $change,
            'note' => Str::limit("Expense: {$expense->category}".($expense->note ? " - {$expense->note}" : ''), 200),
        ]);
    }

    private function values(User $user, array $data, ?string $current = null): array
    {
        $amount = Money::fromInput($data['amount']);
        if (! $amount) {
            $this->fail('amount', 'Enter an amount above zero.');
        }
        if ($data['expense_date'] > $this->today($user->business_id)) {
            $this->fail('expense_date', 'The date cannot be in the future.');
        }

        $method = $data['method'] ?? null;
        if (! $method || ($method !== $current && ! in_array($method, $this->checkout->payOutMethods($user->business_id), true))) {
            $this->fail('method', 'Choose how it was paid.');
        }

        return ['category' => $data['category'], 'amount' => $amount, 'method' => $method, 'expense_date' => $data['expense_date'],
            'note' => $data['note'] ?? null, 'reference' => $data['reference'] ?? null];
    }

    private function describe(Expense $expense): string
    {
        return "{$expense->category} expense of ".Money::format($expense->amount).($expense->method ? " by {$expense->method}" : '').' dated '.$expense->expense_date->format('d/m/Y');
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
