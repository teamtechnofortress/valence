<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Settings;
use App\Support\Csv;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Activity Logs — /logs (spec Section 15). Entries are only ever read here, never changed. */
class ActivityLogController extends Controller
{
    public function __construct(private Settings $settings) {}

    public function index(Request $request)
    {
        $tab = $request->query('tab') === 'users' ? 'users' : 'logs';
        $filters = $this->filters($request);
        $team = User::with('role')->orderBy('name')->get();

        $data = [
            'tab' => $tab,
            'filters' => $filters,
            'stats' => [
                'online' => $team->filter(fn (User $u) => $u->isActive() && $u->isOnline())->count(),
                'users' => $team->count(),
                'logs' => ActivityLog::count(),
            ],
        ];

        if ($tab === 'users') {
            $latest = fn (array $actions) => ActivityLog::whereIn('id', ActivityLog::whereIn('action', $actions)->where('status', 'success')
                ->whereNotNull('user_id')->selectRaw('MAX(id)')->groupBy('user_id'))->get()->keyBy('user_id');

            return view('logs.index', $data + ['team' => $team, 'signIns' => $latest(['sign-in']), 'signOuts' => $latest(['sign-out'])]);
        }

        return view('logs.index', $data + [
            'logs' => $this->query($request, $filters)->with('user.role')->paginate(50)->withQueryString(),
            // Former members stay in the list: what they did is still in the log.
            'users' => User::withTrashed()->orderBy('name')->get(['id', 'name', 'deleted_at']),
            'actions' => ActivityLog::distinct()->orderBy('action')->pluck('action'),
            'modules' => ActivityLog::distinct()->orderBy('module')->pluck('module'),
        ]);
    }

    public function export(Request $request)
    {
        $filters = $this->filters($request);
        // Fixed before the export logs itself, so the file does not contain its own entry.
        $query = $this->query($request, $filters)->where('id', '<=', (int) ActivityLog::max('id'))->with('user');
        ActivityLogger::log('export', 'Activity Logs', 'Exported the activity log as CSV'
            .($filters ? ' ('.collect($filters)->map(fn ($v, $k) => "{$k}: {$v}")->implode(', ').')' : ''));

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel shows ₦ and accents correctly
            fputcsv($out, ['Date', 'User', 'Status', 'Action', 'Module', 'Description', 'IP Address'], escape: '');
            foreach ($query->lazy(500) as $log) {
                fputcsv($out, array_map([Csv::class, 'safe'], [
                    fmt_datetime($log->created_at), $log->user?->name ?? '—', $log->status, $log->action,
                    $log->module, $log->description, $log->ip_address,
                ]), escape: '');
            }
            fclose($out);
        }, 'activity-log-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array<string, string> only the filters that were filled in and make sense */
    private function filters(Request $request): array
    {
        return collect(['user', 'action', 'module', 'from', 'to', 'q'])
            ->mapWithKeys(fn ($k) => [$k => is_string($v = $request->query($k)) ? trim($v) : ''])
            ->filter(fn (string $v, string $k) => $v !== '' && match ($k) {
                'user' => ctype_digit($v),
                'from', 'to' => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) !== false,
                default => mb_strlen($v) <= 100,
            })->all();
    }

    private function query(Request $request, array $filters): Builder
    {
        $zone = $this->settings->get($request->user()->business_id, 'timezone');
        $day = fn (string $d) => Carbon::parse($d, $zone);
        $like = isset($filters['q']) ? '%'.addcslashes($filters['q'], '%_\\').'%' : null;

        return ActivityLog::query()
            ->when($filters['user'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            ->when($filters['action'] ?? null, fn ($q, $action) => $q->where('action', $action))
            ->when($filters['module'] ?? null, fn ($q, $module) => $q->where('module', $module))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $day($d)->startOfDay()->utc()))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->where('created_at', '<=', $day($d)->endOfDay()->utc()))
            ->when($like, fn ($q) => $q->where(fn ($w) => $w->where('description', 'like', $like)->orWhere('ip_address', 'like', $like)
                ->orWhereIn('user_id', User::withTrashed()->where('name', 'like', $like)->select('id'))))
            ->orderByDesc('id');
    }
}
