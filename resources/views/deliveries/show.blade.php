@extends('layouts.app')
@section('title', 'Delivery '.$delivery->reference())
@section('content')
@php
  $user = auth()->user();
  $sale = $delivery->sale;
  $invoice = $sale->invoice;
  $editable = $user->hasPermission('deliveries.manage') && ! $delivery->isDelivered() && ! $delivery->isCancelled();
@endphp
<div class="page-head">
  <h1>Delivery · {{ $delivery->reference() }}</h1>
  <div class="head-actions">
    <a class="btn" href="{{ route('deliveries.index') }}">Back</a>
    @if($sale->status === 'completed')@can('returns.create')<a class="btn" href="{{ route('sales.returns.create', ['sale' => $sale->id]) }}">Record drinks sent back</a>@endcan @endif
    @if($invoice?->deliveryNote)@can('invoices.view')<a class="btn" href="{{ route('delivery-notes.show', $invoice->deliveryNote) }}">Delivery note {{ $invoice->deliveryNote->number }}</a>@endcan @endif
  </div>
</div>

<div class="grid g2">
  <div class="card">@include('deliveries._panel')</div>
  <div class="card"><table><tbody>
    <tr><td class="muted">Customer</td><td>{{ $delivery->customer?->name ?? 'Walk-in Customer' }}{{ $delivery->customer?->phone ? ' · '.$delivery->customer->phone : '' }}</td></tr>
    @if($invoice)<tr><td class="muted">Invoice</td><td>@can('invoices.view')<a href="{{ route('invoices.show', $invoice) }}">{{ $invoice->number }}</a>@else{{ $invoice->number }}@endcan</td></tr>@endif
    <tr><td class="muted">Sale</td><td>@can('sales.view')<a href="{{ route('sales.show', $sale) }}">{{ $sale->number }}</a>@else{{ $sale->number }}@endcan</td></tr>
    <tr><td class="muted">Delivery date</td><td>{{ fmt_date($delivery->delivery_date->toDateString().' 12:00') }}</td></tr>
    <tr><td class="muted">Address</td><td>{{ $delivery->address ?: '—' }}</td></tr>
    <tr><td class="muted">Note</td><td>{{ $delivery->note ?: '—' }}</td></tr>
  </tbody></table></div>
</div>

<div class="card table-scroll">
  <h2>Items</h2>
  <table><thead><tr><th>Item</th><th>Unit</th><th class="right">Quantity</th></tr></thead><tbody>
    @foreach($sale->items as $item)
      <tr><td>{{ $item->name }}</td><td>{{ $item->bulk_unit ? $item->bulk_unit.' of '.$item->units_per_bulk : 'Single' }}</td><td class="right">{{ (float) $item->quantity }}</td></tr>
    @endforeach
  </tbody></table>
</div>

@if($editable)
<form class="card" style="max-width:620px" method="POST" action="{{ route('deliveries.update', $delivery) }}">@csrf @method('PUT')
  <h2>Edit details</h2>
  <label for="delivery_date">Delivery date</label><input type="date" id="delivery_date" name="delivery_date" value="{{ old('delivery_date', $delivery->delivery_date->toDateString()) }}" required>
  <label for="address">Delivery address</label><input type="text" id="address" name="address" value="{{ old('address', $delivery->address) }}" maxlength="500">
  <label for="note">Note for the driver</label><input type="text" id="note" name="note" value="{{ old('note', $delivery->note) }}" maxlength="500">
  <div class="actions"><button class="btn">Save</button></div>
</form>
@endif

<div class="card table-scroll">
  <h2>History</h2>
  <table><thead><tr><th>When</th><th>Who</th><th>What changed</th></tr></thead><tbody>
    @foreach($history as $entry)
      <tr><td>{{ fmt_datetime($entry->created_at) }}</td><td>{{ $entry->user?->name ?? '—' }}</td><td>{{ Str::after($entry->description, $sale->number.': ') }}</td></tr>
    @endforeach
  </tbody></table>
</div>
@endsection
