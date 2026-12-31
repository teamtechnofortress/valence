<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Escalation;
use App\Models\User;
use App\Services\Escalations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Reports & Escalations on the phone: the website's rules, laid out as JSON. */
class EscalationController extends Controller
{
    public function __construct(private Escalations $escalations) {}

    public function list(Request $request): JsonResponse
    {
        $user = $request->user();
        $status = $request->query('status');
        $reports = Escalation::visibleTo($user)->with('user')
            ->when($status === 'open', fn ($q) => $q->where('status', '!=', 'resolved'))
            ->when(is_string($status) && isset(Escalation::STATUSES[$status]), fn ($q) => $q->where('status', $status))
            ->when(in_array($request->query('priority'), array_keys(Escalation::PRIORITIES), true), fn ($q) => $q->where('priority', $request->query('priority')))
            ->orderByRaw("status = 'resolved'")->orderByRaw("field(priority, 'urgent', 'high', 'medium', 'low')")->orderByDesc('id')->paginate(25);
        $counts = Escalation::visibleTo($user)->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status');

        return response()->json([
            'data' => collect($reports->items())->map(fn (Escalation $r) => [
                'id' => $r->id, 'title' => $r->title, 'sub' => $r->number.' · '.$r->user->name.' · '.fmt_datetime($r->created_at),
                'right' => null, 'tag' => strtoupper($r->priority), 'tone' => $r->priorityTone(),
                'lines' => array_values(array_filter([Escalation::STATUSES[$r->status].' · '.(Escalation::CATEGORIES[$r->category] ?? $r->category), $r->owner_only ? 'Owner only' : null])),
            ])->values(),
            'meta' => ['current_page' => $reports->currentPage(), 'last_page' => $reports->lastPage()],
            'cards' => [
                ['label' => 'New', 'value' => (string) ($counts['new'] ?? 0)],
                ['label' => 'Not resolved yet', 'value' => (string) (($counts['new'] ?? 0) + ($counts['in_review'] ?? 0) + ($counts['in_progress'] ?? 0))],
            ],
            'chips' => ['param' => 'status', 'all' => true, 'options' => collect(['open' => 'Not resolved yet'] + Escalation::STATUSES)->map(fn ($label, $key) => ['key' => (string) $key, 'label' => $label])->values()],
        ]);
    }

    public function options(): JsonResponse
    {
        return response()->json([
            'categories' => collect(Escalation::CATEGORIES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'priorities' => collect(Escalation::PRIORITIES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'locations' => Escalation::LOCATIONS,
            'today' => now()->toDateString(),
            'token' => (string) Str::uuid(),
        ]);
    }

    /** The report itself as JSON; photos are sent next, to /escalations/{id}/files. */
    public function add(Request $request): JsonResponse
    {
        $data = $request->validate(collect(Escalations::rules())->except(['files', 'files.*'])->all(), Escalations::messages());
        $report = $this->escalations->send($request->user(), $data);

        return response()->json(['id' => $report->id, 'number' => $report->number], 201);
    }

    public function files(Request $request, int $escalation): JsonResponse
    {
        $report = Escalation::visibleTo($request->user())->findOrFail($escalation);
        $request->validate(['files' => ['required', 'array', 'max:'.Escalations::MOST_FILES], 'files.*' => Escalations::rules()['files.*']], Escalations::messages());
        $this->escalations->attach($request->user(), $report, $request->file('files'));

        return response()->json(['id' => $report->id], 201);
    }

    public function detail(Request $request, int $escalation): JsonResponse
    {
        $user = $request->user();
        $report = Escalation::visibleTo($user)->with(['user', 'assignee'])->findOrFail($escalation);
        $this->escalations->seen($user, $report);
        $report->load('events.user');
        $reviewer = $this->escalations->reviewer($user);

        return response()->json([
            'id' => $report->id, 'number' => $report->number, 'title' => $report->title,
            'priority' => strtoupper($report->priority), 'tone' => $report->priorityTone(),
            'status' => $report->status, 'status_label' => Escalation::STATUSES[$report->status],
            'category' => Escalation::CATEGORIES[$report->category] ?? $report->category,
            'location' => $report->location, 'incident' => fmt_date($report->incident_date->toDateString().' 12:00'),
            'sent_by' => $report->user->name, 'sent_at' => fmt_datetime($report->created_at),
            'assigned_to' => $report->assignee?->name, 'owner_only' => $report->owner_only,
            'description' => $report->description, 'files' => collect($report->files)->pluck('name')->values(),
            'can_review' => $reviewer,
            'statuses' => collect(Escalation::STATUSES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'people' => $reviewer ? $this->escalations->assignable($report)->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values() : [],
            'history' => $report->events->map(fn ($e) => [
                'who' => $e->user->name, 'at' => fmt_datetime($e->created_at), 'type' => $e->type, 'detail' => $e->detail, 'body' => $e->body,
            ])->values(),
        ]);
    }

    public function comment(Request $request, int $escalation): JsonResponse
    {
        $report = Escalation::visibleTo($request->user())->findOrFail($escalation);
        $data = $request->validate(['body' => ['required', 'string', 'max:3000']]);
        $this->escalations->comment($request->user(), $report, $data['body']);

        return response()->json(['message' => 'Comment added.']);
    }

    public function status(Request $request, int $escalation): JsonResponse
    {
        $report = Escalation::visibleTo($request->user())->findOrFail($escalation);
        abort_unless($this->escalations->reviewer($request->user()), 403, 'Only the Manager or the Owner can change the status.');
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(Escalation::STATUSES))],
            'body' => [Rule::requiredIf($request->input('status') === 'resolved'), 'nullable', 'string', 'max:3000'],
        ], ['body.required' => 'Write what was done (Action Taken) before marking it Resolved.']);
        $this->escalations->changeStatus($request->user(), $report, $data['status'], $data['body'] ?? null);

        return response()->json(['message' => 'Saved.']);
    }

    public function assign(Request $request, int $escalation): JsonResponse
    {
        $report = Escalation::visibleTo($request->user())->findOrFail($escalation);
        abort_unless($this->escalations->reviewer($request->user()), 403, 'Only the Manager or the Owner can assign a report.');
        $data = $request->validate(['assigned_to' => ['required', Rule::in($this->escalations->assignable($report)->pluck('id')->all())]]);
        $person = User::findOrFail($data['assigned_to']);
        $this->escalations->assign($request->user(), $report, $person);

        return response()->json(['message' => "Assigned to {$person->name}."]);
    }
}
