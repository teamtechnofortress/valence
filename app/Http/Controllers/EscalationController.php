<?php

namespace App\Http\Controllers;

use App\Models\Escalation;
use App\Models\User;
use App\Services\Escalations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Reports & Escalations. A report, once sent, is never edited or deleted: everything that happens to it
 * (seen, comment, status, assigned) is added to its history with the person and the time. That history
 * is the record of who was told what, and when.
 */
class EscalationController extends Controller
{
    public function __construct(private Escalations $escalations) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(array_merge(array_keys(Escalation::STATUSES), ['open']))],
            'priority' => ['nullable', Rule::in(array_keys(Escalation::PRIORITIES))],
            'category' => ['nullable', Rule::in(array_keys(Escalation::CATEGORIES))],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $reviewer = $this->reviewer($user);
        $filters = array_filter($filters);

        $query = Escalation::visibleTo($user)
            ->when($filters['status'] ?? null, fn ($q, $s) => $s === 'open' ? $q->where('status', '!=', 'resolved') : $q->where('status', $s))
            ->when($filters['priority'] ?? null, fn ($q, $v) => $q->where('priority', $v))
            ->when($filters['category'] ?? null, fn ($q, $v) => $q->where('category', $v))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('incident_date', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('incident_date', '<=', $v));

        return view('escalations.index', [
            'reports' => (clone $query)->with(['user', 'assignee'])
                ->orderByRaw("status = 'resolved'")
                ->orderByRaw("field(priority, 'urgent', 'high', 'medium', 'low')")
                ->orderByDesc('id')->paginate(25)->withQueryString(),
            'filters' => $filters,
            'reviewer' => $reviewer,
            'counts' => Escalation::visibleTo($user)->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status'),
        ]);
    }

    public function create(Request $request)
    {
        return view('escalations.create', ['token' => (string) Str::uuid(), 'canKeepFromManager' => true]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(Escalations::rules(), Escalations::messages());
        $report = $this->escalations->send($request->user(), $data, $request->file('files', []));

        return redirect()->route('escalations.show', $report)->with('success', "Your report {$report->number} was sent. It is now on record.");
    }

    public function show(Request $request, int $escalation)
    {
        $user = $request->user();
        $report = Escalation::visibleTo($user)->with(['user', 'assignee', 'events.user'])->findOrFail($escalation);

        $this->escalations->seen($user, $report);
        $report->load('events.user');

        return view('escalations.show', ['report' => $report, 'reviewer' => $this->reviewer($user), 'assignable' => $this->escalations->assignable($report)]);
    }

    public function comment(Request $request, int $escalation)
    {
        $user = $request->user();
        $report = Escalation::visibleTo($user)->findOrFail($escalation);
        $data = $request->validate(['body' => ['required', 'string', 'max:3000']]);
        $this->escalations->comment($user, $report, $data['body']);

        return back()->with('success', 'Comment added.');
    }

    public function status(Request $request, int $escalation)
    {
        $user = $request->user();
        $report = Escalation::visibleTo($user)->findOrFail($escalation);
        abort_unless($this->reviewer($user), 403, 'Only the Manager or the Owner can change the status.');
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(Escalation::STATUSES))],
            'body' => [Rule::requiredIf($request->input('status') === 'resolved'), 'nullable', 'string', 'max:3000'],
        ], ['body.required' => 'Write what was done (Action Taken) before marking it Resolved.']);

        $this->escalations->changeStatus($user, $report, $data['status'], $data['body'] ?? null);

        return back()->with('success', 'Saved.');
    }

    public function assign(Request $request, int $escalation)
    {
        $user = $request->user();
        $report = Escalation::visibleTo($user)->findOrFail($escalation);
        abort_unless($this->reviewer($user), 403, 'Only the Manager or the Owner can assign a report.');
        $data = $request->validate(['assigned_to' => ['required', Rule::in($this->escalations->assignable($report)->pluck('id')->all())]]);
        $person = User::findOrFail($data['assigned_to']);
        $this->escalations->assign($user, $report, $person);

        return back()->with('success', "Assigned to {$person->name}.");
    }

    public function file(Request $request, int $escalation, string $file)
    {
        $report = Escalation::visibleTo($request->user())->findOrFail($escalation);
        $found = collect($report->files)->firstWhere('id', $file);
        abort_unless($found && Storage::disk('local')->exists($this->folder($report).'/'.$file), 404);

        return response()->file(Storage::disk('local')->path($this->folder($report).'/'.$file), [
            'Content-Disposition' => 'inline; filename="'.$report->number.'-'.pathinfo($file, PATHINFO_FILENAME).'.'.pathinfo($file, PATHINFO_EXTENSION).'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function reviewer(User $user): bool
    {
        return $this->escalations->reviewer($user);
    }

    private function folder(Escalation $report): string
    {
        return $this->escalations->folder($report);
    }
}
