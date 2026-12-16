@extends('layouts.app')
@section('title', 'Invoices')
@section('content')
@php $value = fn ($key) => $filters[$key] ?? ''; @endphp
<div class="page-head">
  <div><h1>Invoices</h1><p class="muted" style="margin:2px 0 0">Bill a customer, then mark it paid to complete the sale automatically.</p></div>
  <div class="head-actions">@can('settings.edit')<a class="btn" href="{{ route('invoices.accounts') }}">Payment Accounts</a>@endcan @can('invoices.create')<a class="btn primary" href="{{ route('invoices.create') }}">+ New Invoice</a>@endcan</div>
</div>

<div class="grid g4 inv-stats">
  <div class="card c1"><div class="stat-label">Total invoices</div><div class="stat" data-figure="count">{{ $stats['count'] }}</div></div>
  <div class="card c2"><div class="stat-label">Unpaid / open</div><div class="stat" data-figure="open">{{ $stats['pending'] + $stats['overdue'] }}</div>@if($stats['overdue'])<div class="small muted">{{ $stats['overdue'] }} overdue</div>@endif</div>
  <div class="card c3"><div class="stat-label">Outstanding</div><div class="stat" data-figure="outstanding">{{ money($stats['outstanding']) }}</div></div>
  <div class="card c4"><div class="stat-label">Paid value</div><div class="stat" data-figure="value">{{ money($stats['value']) }}</div></div>
</div>

<form class="inv-search" method="GET" action="{{ route('invoices.index') }}">
  <div class="inv-search-row">
    <input type="text" name="q" value="{{ $search }}" placeholder="Search invoice # or customer…" aria-label="Search invoice number or customer">
    <select name="tab" aria-label="Status">@foreach($tabs as $key => $label)<option value="{{ $key }}" @selected($tab === $key)>{{ $key === 'all' ? 'All statuses' : $label }}</option>@endforeach</select>
    <button class="btn primary">Filter</button>
    @if($filters || $search !== '' || $tab !== 'all')<a class="btn" href="{{ route('invoices.index') }}">Reset</a>@endif
  </div>
  <details @if($filters) open @endif><summary class="small muted">More filters: date and amount</summary>
    <div class="card filters">
      <div><label for="f-from">From</label><input type="date" id="f-from" name="from" value="{{ $value('from') }}"></div>
      <div><label for="f-to">To</label><input type="date" id="f-to" name="to" value="{{ $value('to') }}"></div>
      <div style="width:130px"><label for="f-min">Min ₦</label><input type="text" inputmode="decimal" id="f-min" name="min" value="{{ $value('min') }}"></div>
      <div style="width:130px"><label for="f-max">Max ₦</label><input type="text" inputmode="decimal" id="f-max" name="max" value="{{ $value('max') }}"></div>
    </div>
  </details>
</form>

<div class="card table-scroll credit-list inv-list">
  <table>
    <thead><tr><th>Invoice #</th><th>Customer</th><th>Total</th><th>Status</th><th>Due</th><th>Created</th><th>Actions</th></tr></thead>
    <tbody>
    @forelse($invoices as $invoice)
      @php [$tone, $word] = $invoice->state($today); $total = $invoice->sale ? $invoice->sale->netTotal() : $invoice->quoted_total; @endphp
      <tr>
        <td><b>{{ $invoice->number }}</b></td>
        <td>{{ $invoice->buyerName() }}<div class="small muted">via {{ $invoice->order_channel }}</div></td>
        <td class="inv-total">{{ $total === null ? '—' : money($total) }}</td>
        <td><span class="badge {{ $word === 'Unpaid' ? 'unpaid' : $tone }}">{{ $word }}</span></td>
        <td>{{ fmt_date($invoice->due_date->toDateString().' 12:00') }}</td>
        <td>{{ fmt_date($invoice->invoice_date->toDateString().' 12:00') }}</td>
        <td><a class="btn sm view" href="{{ route('invoices.show', $invoice) }}">View</a></td>
      </tr>
    @empty
      <tr><td colspan="7" class="muted" style="text-align:center;padding:24px">{{ $filters || $search !== '' || $tab !== 'all' ? 'No invoices here.' : 'No invoices yet.' }}</td></tr>
    @endforelse
    </tbody>
  </table>
  @if($invoices->hasPages())
  <div class="pager">
    <span class="muted small">{{ $invoices->firstItem() }}–{{ $invoices->lastItem() }} of {{ $invoices->total() }}</span>
    @if($invoices->previousPageUrl())<a class="btn sm" href="{{ $invoices->previousPageUrl() }}">Previous</a>@endif
    @if($invoices->nextPageUrl())<a class="btn sm" href="{{ $invoices->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
</div>
@endsection
