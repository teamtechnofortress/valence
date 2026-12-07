@extends('layouts.app')
@section('title', $order ? 'Edit '.$order->number : 'New Purchase Order')
@section('content')
<div class="page-head"><h1>{{ $order ? 'Edit · '.$order->number : 'New Purchase Order' }}</h1><a class="btn" href="{{ $order ? route('purchase-orders.show', $order) : route('purchase-orders.index') }}">Back</a></div>
<div class="banner info">A purchase order only plans the goods — no stock is added yet. When they arrive, receive the order to turn it into a purchase.</div>

<form class="card" method="POST" action="{{ $order ? route('purchase-orders.update', $order) : route('purchase-orders.store') }}">@csrf
  @if($order) @method('PUT') @else
  <input type="hidden" name="token" value="{{ old('token', $token) }}">
  <label>Order To <span class="req">*</span></label>
  @foreach(\Illuminate\Support\Arr::except(\App\Models\PurchaseOrder::ORDER_TO, 'warehouse') as $key => $label)
    <label class="inline"><input type="radio" name="order_to" value="{{ $key }}" required @checked(old('order_to', 'supplier') === $key)><span>{{ $label }}</span></label>
  @endforeach
  @endif

  <div class="grid-2">
    <div><label for="supplier_id">Supplier <span class="req">*</span></label>
      <select id="supplier_id" name="supplier_id" required><option value="">Choose</option>
        @foreach($suppliers as $s)<option value="{{ $s->id }}" @selected($supplierId === $s->id)>{{ $s->name }}</option>@endforeach</select>
      <p class="help">Not listed? Add them under <a href="{{ route('suppliers.index') }}">Suppliers</a> first — another business too.</p></div>
    <div><label for="expected_date">Expected delivery date</label><input type="date" id="expected_date" name="expected_date" value="{{ old('expected_date', $order?->expected_date?->toDateString()) }}" @if(! $order) min="{{ $today }}" @endif></div>
  </div>

  <h3 class="form-section">Order items</h3>
  @if($choices === [])<p class="help">Add your drinks under <a href="{{ route('products.index') }}">Products</a> first.</p>@endif
  @include('purchases._lines', ['paperwork' => false, 'taxRate' => $order ? (string) (float) $order->tax_rate : '0'])

  <label for="notes">Notes</label><textarea id="notes" name="notes" rows="2" maxlength="1000">{{ old('notes', $order?->notes) }}</textarea>
  <div class="actions"><button class="btn primary">{{ $order ? 'Save Changes' : 'Save Order' }}</button><a class="btn" href="{{ $order ? route('purchase-orders.show', $order) : route('purchase-orders.index') }}">Cancel</a></div>
</form>
@endsection
