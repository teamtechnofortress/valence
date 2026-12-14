@extends('layouts.app')
@section('title', 'Activity Logs')
@section('content')
@php $value = fn ($key) => $filters[$key] ?? ''; @endphp
<div class="page-head"><h1>Activity Logs</h1>
  @if($tab === 'logs')@can('logs.export')<a class="btn primary" href="{{ route('logs.export', $filters) }}">Export Excel</a>@endcan @endif</div>

<div class="grid g3 stat-cards">
  <div class="card"><div class="stat-label">Online users</div><div class="stat" data-figure="online">{{ number_format($stats['online']) }}</div></div>
  <div class="card"><div class="stat-label">Total users</div><div class="stat" data-figure="users">{{ number_format($stats['users']) }}</div></div>
  <div class="card"><div class="stat-label">Total logs</div><div class="stat" data-figure="logs">{{ number_format($stats['logs']) }}</div></div>
</div>

<div class="tabs">
  <a class="tab {{ $tab === 'logs' ? 'active' : '' }}" href="{{ route('logs.index') }}">Activity Logs</a>
  <a class="tab {{ $tab === 'users' ? 'active' : '' }}" href="{{ route('logs.index', ['tab' => 'users']) }}">Users Status</a>
</div>

@if($tab === 'users')
<div class="card table-scroll">
  <table>
    <thead><tr><th>User</th><th>Role</th><th>Account</th><th>Presence</th><th>Last seen</th><th>Last sign-in</th><th>IP address</th></tr></thead>
    <tbody>
    @foreach($team as $u)
      @php
        $online = $u->isActive() && $u->isOnline();
        $in = $signIns[$u->id] ?? null;
        $seen = $u->last_seen_at ?? ($signOuts[$u->id]->created_at ?? null);
      @endphp
      <tr>
        <td><b>{{ $u->name }}</b><div class="small muted">{{ $u->username }}</div></td>
        <td>{{ $u->role->name }}</td>
        <td><span class="badge {{ $u->isActive() ? 'ok' : 'off' }}">{{ ucfirst($u->status) }}</span></td>
        <td><span class="badge {{ $online ? 'ok' : 'off' }}">{{ $online ? 'Online' : 'Offline' }}</span></td>
        <td>{{ $seen ? fmt_datetime($seen) : 'Never' }}</td>
        <td>{{ $in ? fmt_datetime($in->created_at) : 'Never' }}</td>
        <td>{{ $in?->ip_address ?? '—' }}</td>
      </tr>
    @endforeach
    </tbody>
  </table>
  <p class="help">Online means active in the last {{ config('wholesale.online_window_minutes') }} minutes and not signed out.</p>
</div>
@else
<form class="card filters" method="GET" action="{{ route('logs.index') }}">
  <div><label for="f-q">Search</label><input type="text" id="f-q" name="q" value="{{ $value('q') }}" placeholder="Description, name or IP"></div>
  <div><label for="f-user">User</label><select id="f-user" name="user"><option value="">All</option>
    @foreach($users as $u)<option value="{{ $u->id }}" @selected($value('user') === (string) $u->id)>{{ $u->name }}{{ $u->trashed() ? ' (removed)' : '' }}</option>@endforeach</select></div>
  <div><label for="f-action">Action</label><select id="f-action" name="action"><option value="">All</option>
    @foreach($actions as $a)<option value="{{ $a }}" @selected($value('action') === $a)>{{ ucfirst($a) }}</option>@endforeach</select></div>
  <div><label for="f-module">Module</label><select id="f-module" name="module"><option value="">All</option>
    @foreach($modules as $m)<option value="{{ $m }}" @selected($value('module') === $m)>{{ $m }}</option>@endforeach</select></div>
  <div><label for="f-from">From</label><input type="date" id="f-from" name="from" value="{{ $value('from') }}"></div>
  <div><label for="f-to">To</label><input type="date" id="f-to" name="to" value="{{ $value('to') }}"></div>
  <button class="btn primary">Apply</button>
  <a class="btn" href="{{ route('logs.index') }}">Reset</a>
</form>

<div class="card table-scroll">
  <table>
    <thead><tr><th>Date</th><th>User</th><th>Status</th><th>Action</th><th>Module</th><th>Description</th><th>IP address</th></tr></thead>
    <tbody>
    @forelse($logs as $log)
      <tr data-log="{{ $log->id }}">
        <td style="white-space:nowrap">{{ fmt_datetime($log->created_at) }}</td>
        <td>{{ $log->user?->name ?? '—' }}<div class="small muted">{{ $log->user?->role?->name }}</div></td>
        <td><span class="badge {{ $log->status === 'success' ? 'ok' : 'bad' }}">{{ ucfirst($log->status) }}</span></td>
        <td>{{ ucfirst($log->action) }}</td>
        <td>{{ $log->module }}</td>
        <td style="min-width:260px">{{ $log->description }}</td>
        <td>{{ $log->ip_address ?? '—' }}</td>
      </tr>
    @empty
      <tr><td colspan="7" class="muted" style="text-align:center;padding:24px">{{ $filters ? 'Nothing matches these filters.' : 'Nothing logged yet.' }}</td></tr>
    @endforelse
    </tbody>
  </table>
  @if($logs->hasPages())
  <div class="pager">
    <span class="muted small">{{ $logs->firstItem() }}–{{ $logs->lastItem() }} of {{ $logs->total() }}</span>
    @if($logs->previousPageUrl())<a class="btn sm" href="{{ $logs->previousPageUrl() }}">Previous</a>@endif
    @if($logs->nextPageUrl())<a class="btn sm" href="{{ $logs->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
</div>
@endif
@endsection
