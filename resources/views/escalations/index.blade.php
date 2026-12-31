@extends('layouts.app')
@section('title', 'Reports & Escalations')
@section('content')
@php $value = fn ($key) => $filters[$key] ?? ''; $open = ($counts['new'] ?? 0) + ($counts['in_review'] ?? 0) + ($counts['in_progress'] ?? 0); @endphp
<div class="page-head"><h1>Reports &amp; Escalations</h1><div class="head-actions"><a class="btn primary" href="{{ route('escalations.create') }}">New Report</a></div></div>

<div class="grid g4 stat-cards">
  @foreach(\App\Models\Escalation::STATUSES as $key => $label)
    <a class="card" href="{{ route('escalations.index', ['status' => $key]) }}" style="text-decoration:none;color:inherit"><div class="stat-label">{{ $label }}</div><div class="stat" data-figure="{{ $key }}">{{ number_format($counts[$key] ?? 0) }}</div></a>
  @endforeach
</div>

<form class="card filters" method="GET" action="{{ route('escalations.index') }}">
  <div><label for="f-status">Status</label><select id="f-status" name="status"><option value="">All</option><option value="open" @selected($value('status') === 'open')>Not resolved yet</option>
    @foreach(\App\Models\Escalation::STATUSES as $key => $label)<option value="{{ $key }}" @selected($value('status') === $key)>{{ $label }}</option>@endforeach</select></div>
  <div><label for="f-priority">Priority</label><select id="f-priority" name="priority"><option value="">All</option>
    @foreach(\App\Models\Escalation::PRIORITIES as $key => $label)<option value="{{ $key }}" @selected($value('priority') === $key)>{{ ucfirst($key) }}</option>@endforeach</select></div>
  <div><label for="f-category">Category</label><select id="f-category" name="category"><option value="">All</option>
    @foreach(\App\Models\Escalation::CATEGORIES as $key => $label)<option value="{{ $key }}" @selected($value('category') === $key)>{{ $label }}</option>@endforeach</select></div>
  <div><label for="f-from">From</label><input type="date" id="f-from" name="from" value="{{ $value('from') }}"></div>
  <div><label for="f-to">To</label><input type="date" id="f-to" name="to" value="{{ $value('to') }}"></div>
  <button class="btn">Filter</button>
  @if($filters)<a class="btn" href="{{ route('escalations.index') }}">Reset</a>@endif
</form>

<div class="card table-scroll">
  <table data-table="escalations">
    <thead><tr><th>Report</th><th>Priority</th><th>Category</th><th>Status</th><th>Sent by</th><th>Incident</th><th></th></tr></thead>
    <tbody>
    @forelse($reports as $report)
      <tr>
        <td><b>{{ $report->title }}</b><div class="small muted">{{ $report->number }}@if($report->owner_only) · Owner only @endif @if($report->assignee) · Assigned to {{ $report->assignee->name }} @endif</div></td>
        <td><span class="badge {{ $report->priorityTone() }}">{{ strtoupper($report->priority) }}</span></td>
        <td>{{ \App\Models\Escalation::CATEGORIES[$report->category] ?? $report->category }}</td>
        <td><span class="badge {{ $report->status === 'resolved' ? 'ok' : ($report->status === 'new' ? 'plan' : 'off') }}">{{ \App\Models\Escalation::STATUSES[$report->status] }}</span></td>
        <td>{{ $report->user->name }}<div class="small muted">{{ fmt_datetime($report->created_at) }}</div></td>
        <td>{{ fmt_date($report->incident_date->toDateString().' 12:00') }}<div class="small muted">{{ $report->location }}</div></td>
        <td class="right"><a class="btn sm" href="{{ route('escalations.show', $report) }}">Open</a></td>
      </tr>
    @empty
      <tr><td colspan="7" class="muted" style="text-align:center;padding:24px">{{ $filters ? 'No reports match.' : ($reviewer ? 'No reports yet.' : 'You have not sent any report yet.') }}</td></tr>
    @endforelse
    </tbody>
  </table>
  @if($reports->hasPages())
  <div class="pager">
    <span class="muted small">{{ $reports->firstItem() }}–{{ $reports->lastItem() }} of {{ $reports->total() }}</span>
    @if($reports->previousPageUrl())<a class="btn sm" href="{{ $reports->previousPageUrl() }}">Previous</a>@endif
    @if($reports->nextPageUrl())<a class="btn sm" href="{{ $reports->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
</div>
@unless($reviewer)<p class="muted small">You see the reports you sent, and any report handed to you.</p>@endunless
@endsection
