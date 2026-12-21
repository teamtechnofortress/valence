@extends('layouts.app')
@section('title', 'Returns & Cancellations')
@section('content')
@php $value = fn ($key) => $filters[$key] ?? ''; @endphp
<div class="page-head">
  <h1>Returns &amp; Cancellations</h1>
  <div class="actions">
    <a class="btn" href="{{ route('sales.returns.held') }}">Held loads (unstocked)</a>
    @can('returns.create')<a class="btn primary" href="{{ route('sales.returns.create') }}">New Return / Cancellation</a>@endcan
  </div>
</div>

<form class="card filters" method="GET" action="{{ route('sales.returns') }}">
  <div style="flex:1;min-width:200px"><label for="f-q">Search</label>
    <input type="text" id="f-q" name="q" value="{{ $value('q') }}" placeholder="Return number, sale number or customer"></div>
  <div><label for="f-from">From</label><input type="date" id="f-from" name="from" value="{{ $value('from') }}"></div>
  <div><label for="f-to">To</label><input type="date" id="f-to" name="to" value="{{ $value('to') }}"></div>
  <div><label for="f-reason">Reason</label><select id="f-reason" name="reason"><option value="">All</option>
    @foreach(\App\Models\SaleReturn::REASONS as $key => $label)<option value="{{ $key }}" @selected($value('reason') === $key)>{{ $label }}</option>@endforeach
  </select></div>
  <div><label for="f-status">Status</label><select id="f-status" name="status"><option value="">All</option>
    @foreach(\App\Models\SaleReturn::STATUSES as $key => $label)<option value="{{ $key }}" @selected($value('status') === $key)>{{ $label }}</option>@endforeach
  </select></div>
  <button class="btn">Filter</button>
  @if($filters)<a class="btn" href="{{ route('sales.returns') }}">Reset</a>@endif
</form>

<div class="card" style="overflow-x:auto">
  <table>
    <thead><tr><th>Date</th><th>Return</th><th>Sale</th><th>Customer / Salesman</th><th>Value</th><th>Reason</th><th>Refund method</th><th>Status</th><th>Recorded by</th></tr></thead>
    <tbody>
    @forelse($returns as $return)
      <tr>
        <td>{{ fmt_datetime($return->returned_at) }}</td>
        <td><a href="{{ route('sales.returns.show', $return) }}">{{ $return->number }}</a></td>
        <td>{{ $return->sale->number }}</td>
        <td>{{ $return->customer?->name ?? 'Walk-in Customer' }}</td>
        <td>{{ $return->status === 'swapped' ? '—' : money($return->value) }}</td>
        <td>{{ \App\Models\SaleReturn::REASONS[$return->reason] }}</td>
        <td>{{ $return->settlement() }}</td>
        <td><span class="badge {{ $return->status === 'swapped' ? 'off' : 'ok' }}">{{ \App\Models\SaleReturn::STATUSES[$return->status] }}</span></td>
        <td>{{ $return->user->name }}</td>
      </tr>
    @empty
      <tr><td colspan="9" class="muted" style="text-align:center;padding:24px">No returns {{ $filters ? 'match these filters' : 'yet' }}.</td></tr>
    @endforelse
    </tbody>
  </table>
  @if($returns->hasPages())
  <div class="pager">
    <span class="muted small">{{ $returns->firstItem() }}–{{ $returns->lastItem() }} of {{ $returns->total() }}</span>
    @if($returns->previousPageUrl())<a class="btn sm" href="{{ $returns->previousPageUrl() }}">Previous</a>@endif
    @if($returns->nextPageUrl())<a class="btn sm" href="{{ $returns->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
</div>
@endsection
