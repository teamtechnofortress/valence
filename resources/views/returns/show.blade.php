@extends('layouts.app')
@section('title', $return->number)
@section('content')
@php $qty = fn ($q) => rtrim(rtrim((string) $q, '0'), '.'); @endphp
<div class="page-head">
  <h1>{{ $return->number }} <span class="badge {{ $return->status === 'swapped' ? 'off' : 'ok' }}">{{ \App\Models\SaleReturn::STATUSES[$return->status] }}</span></h1>
  <div style="display:flex;gap:8px">
    <a class="btn" href="{{ route('sales.returns') }}">Back to Returns</a>
    @can('sales.view')
      @if($return->sale->user_id === auth()->id() || auth()->user()->hasPermission('dashboard.view_all_team'))
        <a class="btn" href="{{ route('sales.show', $return->sale) }}">Original sale</a>
      @endif
    @endcan
  </div>
</div>

<div class="card">
  <table class="mini">
    <tr><td>Original sale</td><td>{{ $return->sale->number }}</td></tr>
    <tr><td>{{ $return->customer?->isSalesman() ? 'Salesman' : 'Customer' }}</td><td>{{ $return->customer?->name ?? 'Walk-in Customer' }}</td></tr>
    <tr><td>Date</td><td>{{ fmt_datetime($return->returned_at) }}</td></tr>
    <tr><td>Recorded by</td><td>{{ $return->user->name }}</td></tr>
    <tr><td>Reason</td><td>{{ \App\Models\SaleReturn::REASONS[$return->reason] }}{{ $return->note ? ' — '.$return->note : '' }}</td></tr>
    <tr><td>Value taken off the sale</td><td>{{ money($return->value) }}</td></tr>
    <tr><td>Settled as</td><td><b>{{ $return->settlement() }}</b></td></tr>
    @if($return->store_credit && $return->customer)<tr><td>Store credit now held</td><td>{{ money($return->customer->store_credit) }}</td></tr>@endif
  </table>
</div>

<div class="card" style="overflow-x:auto">
  <table>
    <thead><tr><th>Item</th><th>Quantity</th><th>Where it went</th></tr></thead>
    <tbody>
    @foreach($return->items as $item)
      <tr>
        <td>{{ $item->name }}</td>
        <td>{{ $qty($item->quantity) }}</td>
        <td>{{ $item->damaged ? 'Damaged Stock (replaced with good stock)' : ($item->product_id ? 'Back into stock' : 'Service') }}</td>
      </tr>
    @endforeach
    </tbody>
  </table>
</div>
@endsection
