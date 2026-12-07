@extends('layouts.app')
@section('title', 'Record a Crate Return')
@section('content')
@php
  $customers = $holding->unique('customer_id');
  $types = $holding->unique('crate_type_id');
  $customer = (int) old('customer_id', $chosen['customer']);
  $type = (int) old('crate_type_id', $chosen['type'] ?: ($types->count() === 1 ? $types->first()->crate_type_id : 0));
@endphp
<div class="page-head"><h1>Record a Crate Return</h1><a class="btn" href="{{ route('crates.index') }}">Back</a></div>

@if($holding->isEmpty())
  <div class="card" style="max-width:620px"><p>No customer owes any crates, so there is nothing to return.</p></div>
@else
<form class="card" style="max-width:620px" method="POST" action="{{ route('crates.return.store') }}">@csrf
  <input type="hidden" name="token" value="{{ old('token', $token) }}">
  <label for="customer_id">Customer <span class="req">*</span></label>
  <select id="customer_id" name="customer_id" required>
    <option value="">Choose…</option>
    @foreach($customers as $row)<option value="{{ $row->customer_id }}" @selected($customer === (int) $row->customer_id)>{{ $row->customer->name }}</option>@endforeach
  </select>
  <label for="crate_type_id">Crate type <span class="req">*</span></label>
  <select id="crate_type_id" name="crate_type_id" required>
    <option value="">Choose…</option>
    @foreach($types as $row)<option value="{{ $row->crate_type_id }}" @selected($type === (int) $row->crate_type_id)>{{ $row->crateType->name }}</option>@endforeach
  </select>
  <p class="help" id="owes" aria-live="polite"></p>
  <div class="grid-2">
    <div><label for="returned">Quantity returned</label><input type="number" id="returned" name="returned" min="0" step="1" value="{{ old('returned') }}" placeholder="0"></div>
    <div><label for="damaged">Quantity damaged</label><input type="number" id="damaged" name="damaged" min="0" step="1" value="{{ old('damaged') }}" placeholder="0"></div>
  </div>
  <p class="help">Count damaged crates only under “damaged”, not under “returned” as well. Both come off what the customer owes.</p>
  <label for="entry_date">Date <span class="req">*</span></label><input type="date" id="entry_date" name="entry_date" value="{{ old('entry_date', $today) }}" max="{{ $today }}" required>
  <label for="note">Note</label><input type="text" id="note" name="note" value="{{ old('note') }}" maxlength="500">
  <div class="actions"><button class="btn primary">Save Return</button></div>
  <p class="help">This changes only the crate balance. No sale total and no drink stock changes.</p>
</form>
<script>
(function () {
  var owed = @json($holding->mapWithKeys(fn ($r) => [$r->customer_id.':'.$r->crate_type_id => (int) $r->balance]));
  var customer = document.getElementById('customer_id'), type = document.getElementById('crate_type_id'), line = document.getElementById('owes');
  function show() {
    line.textContent = customer.value && type.value ? 'Owes now: ' + (owed[customer.value + ':' + type.value] || 0) : '';
  }
  customer.addEventListener('change', show);
  type.addEventListener('change', show);
  show();
})();
</script>
@endif
@endsection
