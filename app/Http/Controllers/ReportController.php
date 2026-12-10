<?php

namespace App\Http\Controllers;

use App\Models\CreditPayment;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Payment;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Services\ActivityLogger;
use App\Services\Checkout;
use App\Services\Reports;
use App\Support\Xlsx;
use Dompdf\Dompdf;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Reports — /reports (spec Section 13): the screen, Print, PDF and Excel of the same figures. */
class ReportController extends Controller
{
    public function __construct(private Reports $reports, private Checkout $checkout) {}

    public function index(Request $request)
    {
        return view('reports.index', [
            'reports' => collect(Reports::LIST)->filter(fn ($r, $key) => $this->mayOpen($request, $key)),
            'vat' => (float) ($this->checkout->taxFor($request->user()->business_id)['rate']),
        ]);
    }

    public function show(Request $request, string $report)
    {
        [$filters, $invalid] = $this->filters($request, $report);
        if ($invalid) {
            return $invalid;
        }
        $data = $this->data($request, $report, $filters);

        return view('reports.show', $data + [
            'methods' => $report === 'sales' ? collect($this->checkout->tenders($request->user()->business_id))
                ->merge(Payment::distinct()->pluck('method'))->merge(CreditPayment::distinct()->pluck('method'))
                ->push(Checkout::CREDIT)->unique()->values() : collect(),
            'categories' => Expense::CATEGORIES,
            'salesmen' => $report === 'salesmen' ? Customer::orderBy('name')->get(['id', 'name']) : collect(),
            'periods' => $report === 'salesmen' ? $this->periods($request) : [],
            'statuses' => $report === 'purchases' ? Purchase::STATUSES : Reports::PAYMENT_STATUSES,
            'suppliers' => $report === 'purchases' ? Supplier::withTrashed()->orderBy('name')->get(['id', 'name']) : collect(),
        ]);
    }

    public function print(Request $request, string $report)
    {
        [$filters, $invalid] = $this->filters($request, $report);

        return $invalid ?: view('reports.print', $this->data($request, $report, $filters) + ['pdf' => false]);
    }

    public function pdf(Request $request, string $report)
    {
        [$filters, $invalid] = $this->filters($request, $report);
        if ($invalid) {
            return $invalid;
        }
        $data = $this->data($request, $report, $filters) + ['pdf' => true];

        // DejaVu Sans is the bundled font that has the Naira sign. Nothing is fetched from the web.
        $pdf = new Dompdf(['defaultFont' => 'DejaVu Sans', 'isRemoteEnabled' => false]);
        $pdf->loadHtml(view('reports.print', $data)->render(), 'UTF-8');
        $pdf->setPaper('A4', $data['wide'] ? 'landscape' : 'portrait');
        $pdf->render();
        ActivityLogger::log('export', 'Reports', "Exported {$data['title']} ({$data['period']}) as PDF", $request->user());

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$this->filename($report, $filters).'.pdf"',
        ]);
    }

    public function excel(Request $request, string $report)
    {
        [$filters, $invalid] = $this->filters($request, $report);
        if ($invalid) {
            return $invalid;
        }
        $data = $this->data($request, $report, $filters);

        // Money goes in as a number of naira, so Excel can add it up.
        $cell = fn ($value, string $type, bool $bold = false) => $type === 'money' && is_int($value)
            ? [$value / 100, $bold ? Xlsx::BOLD_MONEY : Xlsx::MONEY]
            : [$value, $bold ? Xlsx::BOLD : Xlsx::PLAIN];

        $summary = [
            [[$data['business']->name, Xlsx::BOLD]],
            [[$data['title'], Xlsx::BOLD]],
            [[$data['period']]],
            [],
            [['Figure', Xlsx::BOLD], ['Value (money in naira)', Xlsx::BOLD], ['Note', Xlsx::BOLD]],
        ];
        foreach ($data['cards'] as $card) {
            $summary[] = [[$card['label']], $cell($card['value'], $card['type']), [$card['note']]];
        }
        foreach ($data['notes'] as $note) {
            $summary[] = [[$note]];
        }
        $sheets = ['Summary' => $summary];

        foreach ($data['tables'] as $table) {
            $types = array_values($table['columns']);
            $rows = [array_map(fn ($label) => [$label, Xlsx::BOLD], array_keys($table['columns']))];
            foreach ($table['rows'] as $row) {
                $rows[] = array_map(fn ($value, $type) => $cell($value, $type), $row, $types);
            }
            if ($table['foot']) {
                $rows[] = array_map(fn ($value, $type) => $cell($value, $type, true), $table['foot'], $types);
            }
            $sheets[$table['title']] = $rows;
        }
        ActivityLogger::log('export', 'Reports', "Exported {$data['title']} ({$data['period']}) as Excel", $request->user());

        return response(Xlsx::build($sheets), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$this->filename($report, $filters).'.xlsx"',
        ]);
    }

    private function data(Request $request, string $report, array $filters): array
    {
        $user = $request->user();
        $built = $this->reports->build($report, $user, $filters);
        $widest = collect($built['tables'])->reject(fn ($t) => $t['excelOnly'])->max(fn ($t) => count($t['columns']));
        $day = fn (string $d) => fmt_date($d.' 12:00');
        $period = $filters['from'] === $filters['to'] ? $day($filters['from']) : $day($filters['from']).' to '.$day($filters['to']);
        foreach (['status' => 'Payment status', 'method' => 'Payment method', 'category' => 'Category', 'supplier' => 'Supplier', 'salesman' => 'Salesman'] as $key => $label) {
            if (! empty($filters[$key])) {
                $shown = match ($key) {
                    'status' => ($report === 'purchases' ? Purchase::STATUSES : Reports::PAYMENT_STATUSES)[$filters[$key]],
                    'supplier' => Supplier::withTrashed()->find($filters[$key])?->name ?? '—',
                    'salesman' => Customer::withTrashed()->find($filters[$key])?->name ?? '—',
                    default => $filters[$key],
                };
                $period .= " · {$label}: {$shown}";
            }
        }

        return $built + [
            'report' => $report,
            'title' => Reports::LIST[$report][0],
            'period' => $period,
            'filters' => $filters,
            'ownOnly' => ! $user->hasPermission('dashboard.view_all_team') && in_array($report, ['sales', 'discounts', 'customers', 'products', 'staff'], true),
            'business' => $user->business,
            'wide' => $widest > 5,
            'dense' => $widest > 8, // small print so every column fits the page
        ];
    }

    private function mayOpen(Request $request, string $report): bool
    {
        // Profit across the business needs sight of everyone's sales.
        return ! in_array($report, ['daily', 'financial', 'salesmen'], true) || $request->user()->hasPermission('dashboard.view_all_team');
    }

    /** @return array{0: array, 1: mixed} usable filters, and a redirect when one is invalid */
    private function filters(Request $request, string $report): array
    {
        abort_unless(isset(Reports::LIST[$report]), 404);
        abort_unless($this->mayOpen($request, $report), 403, 'This report needs “View All Team Transactions”.');

        $input = collect(['from', 'to', 'status', 'method', 'category', 'supplier', 'salesman'])->mapWithKeys(fn ($k) => [$k => $request->query($k)])
            ->filter(fn ($v) => is_string($v) && $v !== '')->all();
        // A day summary opens on today, the others on this month so far. One date alone still makes sense.
        $today = $this->reports->today($request->user()->business_id);
        $input['to'] ??= $report === 'daily' ? ($input['from'] ?? $today) : max($today, $input['from'] ?? $today);
        $input['from'] ??= $report === 'daily' || ! strtotime($input['to'])
            ? $input['to']
            : Carbon::parse(min($input['to'], $today))->startOfMonth()->toDateString();

        $validator = Validator::make($input, [
            'from' => ['bail', 'date_format:Y-m-d', 'after:1999-12-31'],
            'to' => ['bail', 'date_format:Y-m-d', 'after_or_equal:from', 'before:2100-01-01'],
            'status' => [Rule::in(array_keys(Reports::PAYMENT_STATUSES))],
            'method' => ['string', 'max:60'],
            'category' => [Rule::in(Expense::CATEGORIES)],
            'supplier' => ['integer'],
            'salesman' => ['integer'],
        ], ['to.after_or_equal' => 'The “To” date cannot be before the “From” date.']);

        return $validator->fails()
            ? [[], redirect()->route('reports.show', $report)->withErrors($validator)]
            : [$input, null];
    }

    /** Today, this week, this month and this year, as From and To dates. */
    private function periods(Request $request): array
    {
        $today = Carbon::parse($this->reports->today($request->user()->business_id));
        $to = fn (Carbon $from) => ['from' => $from->toDateString(), 'to' => $today->toDateString()];

        return ['Today' => $to($today->copy()), 'This week' => $to($today->copy()->startOfWeek(Carbon::MONDAY)),
            'This month' => $to($today->copy()->startOfMonth()), 'This year' => $to($today->copy()->startOfYear())];
    }

    private function filename(string $report, array $filters): string
    {
        return "{$report}-report-{$filters['from']}".($filters['from'] === $filters['to'] ? '' : "-to-{$filters['to']}");
    }
}
