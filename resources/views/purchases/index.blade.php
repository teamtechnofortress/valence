@extends('layouts.app')
@section('title', 'Purchases')
@section('content')
@php $value = fn ($key) => $filters[$key] ?? ''; $day = fn ($d) => $d ? fmt_date($d->toDateString().' 12:00') : '—'; @endphp
<div class="page-head"><h1>Purchases</h1>
  @can('purchases.create')<a class="btn primary" href="{{ route('purchases.create') }}">Record New Purchase</a>@endcan</div>

<div class="grid g4 stat-cards">
  <div class="card"><div class="stat-label">Total purchases</div><div class="stat" data-figure="count">{{ number_format($stats['count']) }}</div></div>
  <div class="card"><div class="stat-label">Total value</div><div class="stat" data-figure="value">{{ money($stats['value']) }}</div><div class="small muted">Less anything sent back</div></div>
  <div class="card"><div class="stat-label">Total paid</div><div class="stat" data-figure="paid">{{ money($stats['paid']) }}</div></div>
  <div class="card"><div class="stat-label">Balance due</div><div class="stat" data-figure="due">{{ money($stats['due']) }}</div>
    @if($stats['theyOwe'])<div class="small muted">Suppliers owe you {{ money($stats['theyOwe']) }}</div>@endif</div>
</div>

<form class="card filters" method="GET" action="{{ route('purchases.index') }}">
  <div><label for="f-q">Number</label><input type="text" id="f-q" name="q" value="{{ $value('q') }}" placeholder="PUR-… or invoice no."></div>
  <div><label for="f-status">Payment status</label><select id="f-status" name="status"><option value="">All</option>
    @foreach(\App\Models\Purchase::STATUSES as $key => $label)<option value="{{ $key }}" @selected($value('status') === $key)>{{ $label }}</option>@endforeach</select></div>
  <div><label for="f-supplier">Supplier</label><select id="f-supplier" name="supplier"><option value="">All</option>
    @foreach($suppliers as $s)<option value="{{ $s->id }}" @selected($value('supplier') === (string) $s->id)>{{ $s->name }}</option>@endforeach</select></div>
  <div><label for="f-from">From</label><input type="date" id="f-from" name="from" value="{{ $value('from') }}"></div>
  <div><label for="f-to">To</label><input type="date" id="f-to" name="to" value="{{ $value('to') }}"></div>
  <button class="btn">Filter</button>
  @if($filters)<a class="btn" href="{{ route('purchases.index') }}">Reset</a>@endif
</form>

<div class="card table-scroll credit-list">
  <table>
    <thead><tr><th>Purchase</th><th>Date</th><th>Supplier</th><th>Status</th><th class="right">Total</th><th class="right">Paid</th><th class="right">Balance</th><th>Due</th></tr></thead>
    <tbody>
    @forelse($purchases as $purchase)
      @php [$tone, $word] = $purchase->badge(); @endphp
      <tr>
        <td><a href="{{ route('purchases.show', $purchase) }}"><b>{{ $purchase->number }}</b></a>@if($purchase->invoice_no !== $purchase->number)<div class="small muted">Invoice {{ $purchase->invoice_no }}</div>@endif
          @if($purchase->files)<div class="small"><a href="{{ route('purchases.show', $purchase) }}#supplier-invoice">📎 Supplier's invoice</a></div>@endif</td>
        <td>{{ $day($purchase->purchase_date) }}</td>
        <td>{{ $purchase->supplier->name }}</td>
        <td><span class="badge {{ $tone }}">{{ $word }}</span></td>
        <td class="right">{{ money($purchase->netTotal()) }}</td>
        <td class="right">{{ money($purchase->amount_paid) }}</td>
        <td class="right">{{ money($purchase->balance()) }}</td>
        <td>{{ $day($purchase->due_date) }}</td>
      </tr>
    @empty
      <tr><td colspan="8" class="muted" style="text-align:center;padding:24px">{{ $filters ? 'No purchases match.' : 'No purchases yet.' }}</td></tr>
    @endforelse
    </tbody>
  </table>
  @if($purchases->hasPages())
  <div class="pager">
    <span class="muted small">{{ $purchases->firstItem() }}–{{ $purchases->lastItem() }} of {{ $purchases->total() }}</span>
    @if($purchases->previousPageUrl())<a class="btn sm" href="{{ $purchases->previousPageUrl() }}">Previous</a>@endif
    @if($purchases->nextPageUrl())<a class="btn sm" href="{{ $purchases->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
</div>
@endsection
