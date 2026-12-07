@extends('layouts.app')
@section('title', 'Send from Warehouse')
@section('content')
<div class="page-head"><h1>Send {{ $order->number }} from the Warehouse</h1><a class="btn" href="{{ route('purchase-orders.show', $order) }}">Back</a></div>
<div class="banner info">This records what left the warehouse for {{ $order->store?->name }}. Stock is added only when the store accepts it.</div>

<form class="card" method="POST" action="{{ route('supplies.store', $order) }}">@csrf
  <input type="hidden" name="token" value="{{ old('token', $token) }}">
  <div class="table-scroll"><table>
    <thead><tr><th>Product</th><th class="right">Ordered</th><th>Sending</th>@if($trackBatches)<th>Batch number</th>@endif @if($trackExpiry)<th>Expiry date</th>@endif</tr></thead>
    <tbody>
    @foreach($order->items as $item)
      <tr>
        <td>{{ $item->name }}<div class="small muted">{{ $item->unit }} · {{ money($item->unit_cost) }}</div></td>
        <td class="right">{{ (float) $item->quantity }}</td>
        <td><input type="text" name="qty[{{ $item->id }}]" inputmode="decimal" required maxlength="20" style="width:110px" aria-label="Sending {{ $item->name }}" value="{{ old("qty.{$item->id}", (float) $item->quantity) }}"></td>
        @if($trackBatches)<td><input type="text" name="batch_no[{{ $item->id }}]" maxlength="60" placeholder="Auto" aria-label="Batch number for {{ $item->name }}" value="{{ old("batch_no.{$item->id}") }}"></td>@endif
        @if($trackExpiry)<td><input type="date" name="expiry_date[{{ $item->id }}]" aria-label="Expiry date of {{ $item->name }}" value="{{ old("expiry_date.{$item->id}") }}"></td>@endif
      </tr>
    @endforeach
    </tbody>
  </table></div>
  <p class="help">Enter 0 for anything not being sent. What is left out is not sent later on this order.</p>

  <div class="grid-2">
    <div><label for="sent_date">Sent date <span class="req">*</span></label><input type="date" id="sent_date" name="sent_date" required max="{{ $today }}" min="{{ $order->order_date->toDateString() }}" value="{{ old('sent_date', $today) }}"></div>
  </div>
  <label for="note">Note</label><textarea id="note" name="note" rows="2" maxlength="1000">{{ old('note') }}</textarea>
  <p class="help">“Fulfills purchase order {{ $order->number }}” is added for you.</p>
  <div class="actions"><button class="btn primary">Send Supply</button><a class="btn" href="{{ route('purchase-orders.show', $order) }}">Cancel</a></div>
</form>
@endsection
