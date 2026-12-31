@extends('layouts.app')
@section('title', $report->number)
@section('content')
@php $labels = ['submitted' => 'Sent', 'seen' => 'Seen', 'comment' => 'Comment', 'status' => 'Status changed', 'assigned' => 'Assigned']; @endphp
<div class="page-head"><h1>{{ $report->number }} <span class="badge {{ $report->priorityTone() }}">{{ strtoupper($report->priority) }}</span>
  <span class="badge {{ $report->status === 'resolved' ? 'ok' : 'plan' }}">{{ \App\Models\Escalation::STATUSES[$report->status] }}</span></h1>
  <a class="btn" href="{{ route('escalations.index') }}">Back</a></div>

<div class="card" style="max-width:820px">
  <h2 style="margin-top:0">{{ $report->title }}</h2>
  <table><tbody>
    <tr><td class="muted" style="width:170px">Sent by</td><td>{{ $report->user->name }} · {{ fmt_datetime($report->created_at) }}</td></tr>
    <tr><td class="muted">Category</td><td>{{ \App\Models\Escalation::CATEGORIES[$report->category] ?? $report->category }}</td></tr>
    <tr><td class="muted">Date of incident</td><td>{{ fmt_date($report->incident_date->toDateString().' 12:00') }}</td></tr>
    <tr><td class="muted">Location</td><td>{{ $report->location }}</td></tr>
    <tr><td class="muted">Assigned to</td><td>{{ $report->assignee?->name ?? 'Nobody yet' }}</td></tr>
    @if($report->owner_only)<tr><td class="muted">Who can read it</td><td>Only the Owner</td></tr>@endif
  </tbody></table>
  <h3>What happened</h3>
  <p style="white-space:pre-wrap">{{ $report->description }}</p>
  @if($report->files)
    <h3>Attachments</h3>
    <p>@foreach($report->files as $file)<a class="btn sm" target="_blank" href="{{ route('escalations.file', [$report, $file['id']]) }}">{{ $file['name'] }}</a> @endforeach</p>
  @endif
</div>

<div class="card" style="max-width:820px">
  <h2 style="margin-top:0">History</h2>
  <p class="muted small">Every step is saved with the person and the time. Nothing here can be changed or removed.</p>
  <table data-table="history"><tbody>
    @foreach($report->events as $event)
      <tr>
        <td style="width:190px" class="muted">{{ fmt_datetime($event->created_at) }}</td>
        <td><b>{{ $event->user->name }}</b> <span class="badge off">{{ $labels[$event->type] ?? $event->type }}</span>
          @if($event->detail)<div>{{ $event->detail }}</div>@endif
          @if($event->body)<div style="white-space:pre-wrap">{{ $event->body }}</div>@endif</td>
      </tr>
    @endforeach
  </tbody></table>
</div>

<div class="card" style="max-width:820px">
  <h2 style="margin-top:0">{{ $reviewer ? 'Respond' : 'Add a comment' }}</h2>
  @if($reviewer)
    <form method="POST" action="{{ route('escalations.status', $report) }}">@csrf
      <div class="grid-2">
        <div><label for="status">Status</label><select id="status" name="status">
          @foreach(\App\Models\Escalation::STATUSES as $key => $label)<option value="{{ $key }}" @selected($report->status === $key)>{{ $label }}</option>@endforeach</select></div>
      </div>
      <label for="body">Manager comment / action taken</label>
      <textarea id="body" name="body" rows="3" maxlength="3000">{{ old('body') }}</textarea>
      <p class="help">Required when you mark a report Resolved.</p>
      <div class="actions"><button class="btn primary">Save</button></div>
    </form>
    @if($assignable->isNotEmpty())
    <form method="POST" action="{{ route('escalations.assign', $report) }}" style="margin-top:14px">@csrf
      <label for="assigned_to">Assign to</label>
      <select id="assigned_to" name="assigned_to"><option value="">Choose</option>
        @foreach($assignable as $person)<option value="{{ $person->id }}" @selected($report->assigned_to === $person->id)>{{ $person->name }}</option>@endforeach</select>
      <div class="actions"><button class="btn">Assign</button></div>
    </form>
    @endif
  @else
    <form method="POST" action="{{ route('escalations.comment', $report) }}">@csrf
      <textarea name="body" rows="3" required maxlength="3000" aria-label="Comment"></textarea>
      <div class="actions"><button class="btn primary">Add Comment</button></div>
    </form>
  @endif
</div>
@endsection
