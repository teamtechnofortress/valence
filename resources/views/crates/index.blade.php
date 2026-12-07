@extends('layouts.app')
@section('title', 'Empty Crates')
@section('content')
@php $value = fn ($key) => $filters[$key] ?? ''; @endphp
<div class="page-head"><h1>Empty Crates</h1>
  @can('crates.manage')<a class="btn primary" href="{{ route('crates.return') }}">Record a Return</a>@endcan</div>

<div class="grid g3 stat-cards">
  <div class="card"><div class="stat-label">Crates owed to us</div><div class="stat" data-figure="owed">{{ number_format($owed) }}</div></div>
  <div class="card"><div class="stat-label">Customers holding crates</div><div class="stat" data-figure="holders">{{ number_format($holders) }}</div></div>
  <div class="card"><div class="stat-label">Crates damaged</div><div class="stat" data-figure="damaged">{{ number_format($damaged) }}</div></div>
</div>

<form class="card filters" method="GET" action="{{ route('crates.index') }}">
  <div><label for="f-q">Customer</label><input type="text" id="f-q" name="q" value="{{ $value('q') }}" placeholder="Name or phone"></div>
  <div><label for="f-status">Status</label><select id="f-status" name="status"><option value="">All</option>
    <option value="outstanding" @selected($value('status') === 'outstanding')>Outstanding</option>
    <option value="settled" @selected($value('status') === 'settled')>Settled</option></select></div>
  <div><label for="f-from">Moved from</label><input type="date" id="f-from" name="from" value="{{ $value('from') }}"></div>
  <div><label for="f-to">to</label><input type="date" id="f-to" name="to" value="{{ $value('to') }}"></div>
  <button class="btn">Filter</button>
  @if($filters)<a class="btn" href="{{ route('crates.index') }}">Reset</a>@endif
</form>
@if(isset($filters['from']) || isset($filters['to']))<p class="muted small">Showing who had crates moving in those dates. The figures are the full totals.</p>@endif

<div class="card table-scroll">
  <table>
    <thead><tr><th>Customer</th><th>Crate type</th><th class="right">Out</th><th class="right">Returned</th><th class="right">Damaged</th><th class="right">Balance owed</th><th></th></tr></thead>
    <tbody>
    @forelse($rows as $row)
      <tr>
        <td>@can('customers.view')<a href="{{ route('customers.show', $row->customer_id) }}"><b>{{ $row->customer->name }}</b></a>@else<b>{{ $row->customer->name }}</b>@endcan</td>
        <td>{{ $row->crateType->name }}</td>
        <td class="right">{{ number_format($row->total_out) }}</td>
        <td class="right">{{ number_format($row->total_returned) }}</td>
        <td class="right">{{ number_format($row->total_damaged) }}</td>
        <td class="right">@include('crates._balance', ['balance' => (int) $row->balance])</td>
        <td class="right">@if($row->balance > 0 && auth()->user()->hasPermission('crates.manage'))<a class="btn sm" href="{{ route('crates.return', ['customer' => $row->customer_id, 'type' => $row->crate_type_id]) }}">Return</a>@endif</td>
      </tr>
    @empty
      <tr><td colspan="7" class="muted" style="text-align:center;padding:24px">{{ $filters ? 'Nothing matches.' : 'No crates are out. Crates appear here when a drink with a crate type is sold by the crate to a named customer.' }}</td></tr>
    @endforelse
    </tbody>
  </table>
  @if($rows->hasPages())
  <div class="pager">
    <span class="muted small">{{ $rows->firstItem() }}–{{ $rows->lastItem() }} of {{ $rows->total() }}</span>
    @if($rows->previousPageUrl())<a class="btn sm" href="{{ $rows->previousPageUrl() }}">Previous</a>@endif
    @if($rows->nextPageUrl())<a class="btn sm" href="{{ $rows->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
</div>
@endsection
