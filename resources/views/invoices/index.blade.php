@extends('layouts.app')
@section('title', 'Invoices')
@section('content')
@php $value = fn ($key) => $filters[$key] ?? ''; @endphp
<div class="page-head">
  <h1>Invoices</h1>
  <div class="head-actions">@can('settings.edit')<a class="btn" href="{{ route('invoices.accounts') }}">Payment Accounts</a>@endcan @can('invoices.create')<a class="btn primary" href="{{ route('invoices.create') }}">Create Invoice</a>@endcan</div>
</div>

<div class="grid g4 stat-cards">
  <div class="card"><div class="stat-label">Total invoices</div><div class="stat" data-figure="count">{{ $stats['count'] }}</div></div>
  <div class="card"><div class="stat-label">Total value</div><div class="stat" data-figure="value">{{ money($stats['value']) }}</div><div class="small muted">Paid or sent out, less returns</div></div>
  <div class="card"><div class="stat-label">Unpaid</div><div class="stat" data-figure="pending">{{ $stats['pending'] }}</div></div>
  <div class="card"><div class="stat-label">Overdue</div><div class="stat" data-figure="overdue">{{ $stats['overdue'] }}</div></div>
  <div class="card"><div class="stat-label">Paid</div><div class="stat" data-figure="paid">{{ $stats['paid'] }}</div></div>
</div>

<div class="tabs">
  @foreach($tabs as $key => $label)<a class="tab {{ $tab === $key ? 'active' : '' }}" href="{{ route('invoices.index', ['tab' => $key] + $filters) }}">{{ $label }}</a>@endforeach
</div>

<form class="card filters" method="GET" action="{{ route('invoices.index') }}">
  <input type="hidden" name="tab" value="{{ $tab }}">
  <div><label for="f-from">From</label><input type="date" id="f-from" name="from" value="{{ $value('from') }}"></div>
  <div><label for="f-to">To</label><input type="date" id="f-to" name="to" value="{{ $value('to') }}"></div>
  <div style="width:130px"><label for="f-min">Min ₦</label><input type="text" inputmode="decimal" id="f-min" name="min" value="{{ $value('min') }}"></div>
  <div style="width:130px"><label for="f-max">Max ₦</label><input type="text" inputmode="decimal" id="f-max" name="max" value="{{ $value('max') }}"></div>
  <button class="btn">Filter</button>
  @if($filters)<a class="btn" href="{{ route('invoices.index', ['tab' => $tab]) }}">Reset</a>@endif
</form>

<div class="card table-scroll credit-list">
  <table>
    <thead><tr><th>Invoice</th><th>Date</th><th>Customer</th><th class="right">Total</th><th class="right">Still owed</th><th>Due</th><th>Delivery note</th><th>Status</th></tr></thead>
    <tbody>
    @forelse($invoices as $invoice)
      @php [$tone, $word] = $invoice->state($today); @endphp
      <tr>
        <td><a href="{{ route('invoices.show', $invoice) }}"><b>{{ $invoice->number }}</b></a></td>
        <td>{{ fmt_date($invoice->invoice_date->toDateString().' 12:00') }}</td>
        <td>{{ $invoice->buyerName() }}</td>
        <td class="right">{{ $invoice->sale ? money($invoice->sale->netTotal()) : ($invoice->quoted_total !== null ? money($invoice->quoted_total) : '—') }}</td>
        <td class="right">{{ $invoice->sale ? money($invoice->sale->credit?->outstanding() ?? 0) : ($invoice->quoted_total !== null ? money($invoice->quoted_total) : '—') }}</td>
        <td>{{ fmt_date($invoice->due_date->toDateString().' 12:00') }}</td>
        <td>@if($invoice->deliveryNote)<a href="{{ route('delivery-notes.show', $invoice->deliveryNote) }}">{{ $invoice->deliveryNote->number }}</a>@else — @endif</td>
        <td><span class="badge {{ $tone }}">{{ $word }}</span></td>
      </tr>
    @empty
      <tr><td colspan="8" class="muted" style="text-align:center;padding:24px">{{ $filters || $tab !== 'all' ? 'No invoices here.' : 'No invoices yet.' }}</td></tr>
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
