@extends('layouts.app')
@section('title', $member->name.' · Transactions')
@section('content')
<div class="page-head"><h1>{{ $member->name }}</h1>
  <div class="actions">
    <a class="btn" href="{{ route('users.index') }}">All team</a>
    @can('logs.view')<a class="btn" href="{{ route('logs.index', ['user' => $member->id]) }}">Activity log</a>@endcan
  </div></div>
<p class="muted">{{ $member->role->name }} · {{ $member->username }}</p>

<form class="card filters" method="GET" action="{{ route('users.transactions', $member) }}">
  <div><label for="f-from">From</label><input type="date" id="f-from" name="from" value="{{ $filters['from'] }}"></div>
  <div><label for="f-to">To</label><input type="date" id="f-to" name="to" value="{{ $filters['to'] }}"></div>
  <div><label for="f-type">Type</label><select id="f-type" name="type"><option value="">All</option>
    @foreach($types as $key => $label)<option value="{{ $key }}" @selected($filters['type'] === $key)>{{ $label }}</option>@endforeach</select></div>
  <button class="btn primary">Apply</button>
  <a class="btn" href="{{ route('users.transactions', $member) }}">Reset</a>
</form>

<div class="grid g4 stat-cards">
  <div class="card"><div class="stat-label">Sales made</div><div class="stat" data-figure="count">{{ number_format($totals['count']) }}</div></div>
  <div class="card"><div class="stat-label">Sales value</div><div class="stat" data-figure="sales">{{ money($totals['sales']) }}</div><div class="small muted">Less returns and refunds</div></div>
  <div class="card"><div class="stat-label">Debts collected</div><div class="stat" data-figure="collected">{{ money($totals['collected']) }}</div></div>
  <div class="card"><div class="stat-label">Returns and refunds</div><div class="stat" data-figure="givenBack">{{ number_format($totals['givenBack']) }}</div><div class="small muted">Recorded by them</div></div>
</div>

<div class="card table-scroll">
  <table>
    <thead><tr><th>Date</th><th>Type</th><th>Reference</th><th>Customer / Supplier</th><th>Details</th><th class="right">Amount</th></tr></thead>
    <tbody>
    @forelse($transactions as $t)
      <tr data-type="{{ $t['type'] }}">
        <td style="white-space:nowrap">{{ fmt_datetime($t['at']) }}</td>
        <td>{{ $types[$t['type']] }}</td>
        <td>@if($t['link'] && auth()->user()->hasPermission($t['link'][2]))<a href="{{ route($t['link'][0], $t['link'][1]) }}">{{ $t['reference'] }}</a>@else{{ $t['reference'] }}@endif</td>
        <td>{{ $t['party'] }}</td>
        <td>{{ $t['detail'] }}</td>
        <td class="right">{{ money($t['amount']) }}</td>
      </tr>
    @empty
      <tr><td colspan="6" class="muted" style="text-align:center;padding:24px">Nothing in these dates.</td></tr>
    @endforelse
    </tbody>
  </table>
  @if($transactions->hasPages())
  <div class="pager">
    <span class="muted small">{{ $transactions->firstItem() }}–{{ $transactions->lastItem() }} of {{ $transactions->total() }}</span>
    @if($transactions->previousPageUrl())<a class="btn sm" href="{{ $transactions->previousPageUrl() }}">Previous</a>@endif
    @if($transactions->nextPageUrl())<a class="btn sm" href="{{ $transactions->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
</div>
@endsection
