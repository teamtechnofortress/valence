@extends('layouts.app')
@section('title', 'New Delivery')
@section('content')
<div class="page-head"><h1>New Delivery</h1><a class="btn" href="{{ route('deliveries.index') }}">Back</a></div>
<div class="banner info" style="max-width:620px">A delivery is for an order already sold or invoiced. It moves no stock and no money.</div>
<form class="card" style="max-width:620px" method="POST" action="{{ route('deliveries.store') }}">@csrf
  <label for="sale_id">Order <span class="req">*</span></label>
  <select id="sale_id" name="sale_id" required><option value="">Choose the order</option>
    @foreach($sales as $sale)
      <option value="{{ $sale->id }}" data-address="{{ $sale->invoice?->deliveryNote?->delivery_address ?? $sale->customer?->address }}" @selected($chosen === $sale->id)>{{ $sale->invoice?->number ?? $sale->number }} · {{ $sale->customer?->name ?? 'Walk-in Customer' }} · {{ money($sale->netTotal()) }}</option>
    @endforeach
  </select>
  @if($sales->isEmpty())<p class="help">Every recent order is already on the list. Make a sale or an invoice first.</p>@endif
  <label for="driver_id">Assigned driver</label>
  <select id="driver_id" name="driver_id"><option value="">Not chosen yet</option>
    @foreach($drivers as $driver)<option value="{{ $driver->id }}" @selected((int) old('driver_id') === $driver->id)>{{ $driver->label() }}</option>@endforeach
  </select>
  @if($drivers->isEmpty())<p class="help">Add drivers under <a href="{{ route('settings.show', 'drivers') }}">Settings → Drivers</a>.</p>@endif
  <label for="delivery_date">Delivery date <span class="req">*</span></label><input type="date" id="delivery_date" name="delivery_date" value="{{ old('delivery_date', $today) }}" required>
  <label for="address">Delivery address</label><input type="text" id="address" name="address" value="{{ old('address') }}" maxlength="500">
  <label for="note">Note for the driver</label><input type="text" id="note" name="note" value="{{ old('note') }}" maxlength="500">
  <div class="actions"><button class="btn primary">Save</button><a class="btn" href="{{ route('deliveries.index') }}">Cancel</a></div>
</form>
<script>
(function () {
  var order = document.getElementById('sale_id'), address = document.getElementById('address');
  function fill() { address.value = order.selectedOptions[0].dataset.address || ''; }
  order.addEventListener('change', fill);
  if (order.value && !address.value) fill();
})();
</script>
@endsection
