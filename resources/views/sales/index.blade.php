@extends('layouts.app')
@section('title', 'Sales History')
@section('content')
@php
  $user = auth()->user();
  $query = array_filter($filters + ['tab' => $tab === 'refunded' ? 'refunded' : null]);
  $value = fn ($key) => old($key, $filters[$key] ?? '');
  $qty = fn ($n) => rtrim(rtrim(number_format($n, 3), '0'), '.');
@endphp
<div class="page-head">
  <h1>Sales History</h1>
  <div style="display:flex;gap:8px">
    <a class="btn" href="{{ route('sales.export', $query) }}">Export Excel</a>
    @if($user->hasPermission('sales.edit') && $user->hasPermission('sales.backdate'))
      <button type="button" class="btn" onclick="document.getElementById('import-box').toggleAttribute('hidden')">Import Excel</button>
    @endif
    @can('sales.create')<a class="btn primary" href="{{ route('sales.create') }}">New Sale</a>@endcan
  </div>
</div>

@if($user->hasPermission('sales.edit') && $user->hasPermission('sales.backdate'))
<div class="card" id="import-box" @unless($errors->has('file')) hidden @endunless>
  <h2>Import past sales</h2>
  <p class="muted small">One row per item; rows with the same Sale Number become one sale. Required columns: Sale Number, Date, Item, Quantity, Unit Price, Payments.
    Imported sales are history only: <b>they do not change stock</b>, cannot be refunded, and must be fully paid.
    <a href="{{ route('sales.import.template') }}">Download template</a></p>
  <form method="POST" action="{{ route('sales.import') }}" enctype="multipart/form-data" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
    @csrf
    <input type="file" name="file" accept=".xlsx,.csv" required>
    <button class="btn primary">Import</button>
  </form>
</div>
@endif

<div class="tabs">
  <a class="tab {{ $tab === 'overview' ? 'active' : '' }}" href="{{ route('sales.index') }}">Overview</a>
  <a class="tab {{ $tab === 'refunded' ? 'active' : '' }}" href="{{ route('sales.index', ['tab' => 'refunded']) }}">Refunded History</a>
</div>

@if($stats)
<div class="grid g3" style="margin-bottom:18px">
  <div class="card" style="margin:0"><div class="stat-label">Total Sales</div><div class="stat">{{ money($stats['total']) }}</div></div>
  <div class="card" style="margin:0"><div class="stat-label">Transactions</div><div class="stat">{{ number_format($stats['count']) }}</div></div>
  <div class="card" style="margin:0"><div class="stat-label">Items Sold</div><div class="stat">{{ $qty($stats['items']) }}</div></div>
</div>
<p class="muted small" style="margin-top:-10px">Refunded and cancelled sales and returned drinks are left out. Items Sold counts single units (a crate of 24 counts as 24) plus services.</p>
@endif

<form class="card filters" method="GET" action="{{ route('sales.index') }}">
  @if($tab === 'refunded')<input type="hidden" name="tab" value="refunded">@endif
  <div style="flex:1;min-width:200px"><label for="f-q">Search</label>
    <input type="text" id="f-q" name="q" value="{{ $value('q') }}" placeholder="Sale number, customer, staff or item"></div>
  <div><label for="f-method">Payment method</label><select id="f-method" name="method"><option value="">All</option>
    @foreach($methods as $m)<option value="{{ $m }}" @selected($value('method') === $m)>{{ $m }}</option>@endforeach
    <option value="Credit Sale" @selected($value('method') === 'Credit Sale')>Credit Sale</option>
  </select></div>
  <div><label for="f-from">{{ $tab === 'refunded' ? 'Refunded from' : 'From' }}</label><input type="date" id="f-from" name="from" value="{{ $value('from') }}"></div>
  <div><label for="f-to">To</label><input type="date" id="f-to" name="to" value="{{ $value('to') }}"></div>
  <div style="width:120px"><label for="f-min">Min amount (₦)</label><input type="text" id="f-min" name="min" inputmode="decimal" value="{{ $value('min') }}"></div>
  <div style="width:120px"><label for="f-max">Max amount (₦)</label><input type="text" id="f-max" name="max" inputmode="decimal" value="{{ $value('max') }}"></div>
  <button class="btn">Filter</button>
  @if($filters)<a class="btn" href="{{ route('sales.index', $tab === 'refunded' ? ['tab' => 'refunded'] : []) }}">Reset</a>@endif
</form>

<div class="card" style="overflow-x:auto">
  <table>
    @if($tab === 'refunded')
      <thead><tr><th>Refunded on</th><th>Sale</th><th>Customer</th><th>Sale total</th><th>Money returned</th><th>Method</th><th>Reason</th><th>Refunded by</th></tr></thead>
      <tbody>
      @forelse($sales as $sale)
        <tr>
          <td>{{ fmt_datetime($sale->refund->refunded_at) }}</td>
          <td><a href="{{ route('sales.show', $sale) }}">{{ $sale->number }}</a></td>
          <td>{{ $sale->customer?->name ?? 'Walk-in Customer' }}</td>
          <td>{{ money($sale->total) }}</td>
          <td><b>{{ money($sale->refund->amount) }}</b></td>
          <td>{{ $sale->refund->method ?? '—' }}</td>
          <td>{{ \Illuminate\Support\Str::limit($sale->refund->reason, 60) }}</td>
          <td>{{ $sale->refund->user->name }}</td>
        </tr>
      @empty
        <tr><td colspan="8" class="muted" style="text-align:center;padding:24px">No refunds {{ $filters ? 'match these filters' : 'yet' }}.</td></tr>
      @endforelse
      </tbody>
    @else
      <thead><tr><th>Date</th><th>Sale</th><th>Customer</th><th>Staff</th><th>Lines</th><th>Payment</th><th>Total</th><th>Status</th></tr></thead>
      <tbody>
      @forelse($sales as $sale)
        <tr>
          <td>{{ fmt_datetime($sale->sold_at) }}</td>
          <td><a href="{{ route('sales.show', $sale) }}">{{ $sale->number }}</a>
            @if($sale->source === 'import')<span class="badge off">Imported</span>@elseif($sale->is_backdated)<span class="badge off">Back-dated</span>@endif</td>
          <td>{{ $sale->customer?->name ?? 'Walk-in Customer' }}</td>
          <td>{{ $sale->user->name }}</td>
          <td>{{ $sale->items_count }}</td>
          <td>{{ $sale->payments->pluck('method')->unique()->merge($sale->credit ? ['Credit Sale'] : [])->implode(', ') ?: '—' }}</td>
          <td>{{ money($sale->netTotal()) }}@if($sale->returned_total) <span class="muted small">of {{ money($sale->total) }}</span>@endif</td>
          <td><span class="badge {{ $sale->statusBadge()[0] }}">{{ $sale->statusBadge()[1] }}</span></td>
        </tr>
      @empty
        <tr><td colspan="8" class="muted" style="text-align:center;padding:24px">No sales {{ $filters ? 'match these filters' : 'yet' }}.</td></tr>
      @endforelse
      </tbody>
    @endif
  </table>
  @if($sales->hasPages())
  <div class="pager">
    <span class="muted small">{{ $sales->firstItem() }}–{{ $sales->lastItem() }} of {{ $sales->total() }}</span>
    @if($sales->previousPageUrl())<a class="btn sm" href="{{ $sales->previousPageUrl() }}">Previous</a>@endif
    @if($sales->nextPageUrl())<a class="btn sm" href="{{ $sales->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
</div>

@if($returns)
<div class="card" style="overflow-x:auto" id="returns-history">
  <h2>Returns and cancellations</h2>
  <table>
    <thead><tr><th>Date</th><th>Return</th><th>Sale</th><th>Customer</th><th>Value</th><th>Settled as</th><th>Reason</th><th>Recorded by</th></tr></thead>
    <tbody>
    @forelse($returns as $return)
      <tr>
        <td>{{ fmt_datetime($return->returned_at) }}</td>
        <td>@can('returns.view')<a href="{{ route('sales.returns.show', $return) }}">{{ $return->number }}</a>@else{{ $return->number }}@endcan</td>
        <td><a href="{{ route('sales.show', $return->sale) }}">{{ $return->sale->number }}</a></td>
        <td>{{ $return->customer?->name ?? 'Walk-in Customer' }}</td>
        <td><b>{{ money($return->value) }}</b></td>
        <td>{{ $return->settlement() }}</td>
        <td>{{ \App\Models\SaleReturn::REASONS[$return->reason] }}</td>
        <td>{{ $return->user->name }}</td>
      </tr>
    @empty
      <tr><td colspan="8" class="muted" style="text-align:center;padding:24px">No returns {{ $filters ? 'match these filters' : 'yet' }}.</td></tr>
    @endforelse
    </tbody>
  </table>
  @if($returns->hasPages())
  <div class="pager">
    @if($returns->previousPageUrl())<a class="btn sm" href="{{ $returns->previousPageUrl() }}">Previous</a>@endif
    @if($returns->nextPageUrl())<a class="btn sm" href="{{ $returns->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
</div>
@endif
@endsection
