@extends('layouts.app')
@section('title', $invoice->exists ? 'Edit '.$invoice->number : 'Create Invoice')
@section('content')
@php $full = ! $invoice->exists || $invoice->isDraft(); @endphp
<div class="page-head"><h1>{{ $invoice->exists ? 'Edit '.$invoice->number : 'Create Invoice' }}</h1>
  <a class="btn" href="{{ $invoice->exists ? route('invoices.show', $invoice) : route('invoices.index') }}">Back</a></div>

@if($full)<div class="banner info" style="max-width:760px">Creating the invoice takes the drinks out of stock, records that the customer owes the money and raises a delivery note. Do not also ring it up at New Sale. A draft does none of this.</div>
@else<div class="banner info" style="max-width:760px">The drinks on this invoice have already left stock. To change them, cancel it and create a new one, or record a return.</div>@endif

<form class="card" style="max-width:760px" method="POST" action="{{ $invoice->exists ? route('invoices.update', $invoice) : route('invoices.store') }}">
  @csrf @if($invoice->exists) @method('PUT') @endif
  @if($full)
    <input type="hidden" name="token" value="{{ old('token', $token) }}">
    <label for="customer_id">Customer <span class="req">*</span></label>
    <select id="customer_id" name="customer_id" required><option value="">Choose the customer</option>
      <option value="new" @selected(old('customer_id', $invoice->exists && $invoice->isOneTime() ? 'new' : null) === 'new')>+ Add a new customer (this invoice only)</option>
      @foreach($customers as $c)<option value="{{ $c->id }}" data-address="{{ $c->address }}" @selected(old('customer_id', $invoice->customer_id) == $c->id)>{{ $c->name }}{{ $c->phone ? ' · '.$c->phone : '' }}{{ $c->isBlocked() ? ' (blocked)' : '' }}</option>@endforeach
    </select>
    <div id="one-time" hidden>
      <p class="help">These details are used on this invoice only. They are not saved as a customer, and because nothing can be owed, the invoice is recorded as paid in full by Cash.</p>
      <div class="grid-2">
        <div><label for="buyer_name">Name <span class="req">*</span></label><input type="text" id="buyer_name" name="buyer_name" maxlength="120" value="{{ old('buyer_name', $invoice->buyer_name) }}"></div>
        <div><label for="buyer_phone">Phone number</label><input type="text" id="buyer_phone" name="buyer_phone" maxlength="40" value="{{ old('buyer_phone', $invoice->buyer_phone) }}"></div>
      </div>
      <label for="buyer_address">Address</label><input type="text" id="buyer_address" name="buyer_address" maxlength="500" value="{{ old('buyer_address', $invoice->buyer_address) }}">
    </div>

    <h3 class="form-section">Items</h3>
    <div id="rows">
      @foreach($rows as $i => $row)
      <div class="invoice-row">
        <select name="items[{{ $i }}][what]" aria-label="Item"><option value="">Choose an item</option>
          @foreach($choices as $key => $choice)<option value="{{ $key }}" data-price="{{ $choice['price'] }}" @selected(($row['what'] ?? '') === $key)>{{ $choice['label'] }} · {{ money($choice['price']) }}</option>@endforeach
        </select>
        <input type="text" inputmode="decimal" name="items[{{ $i }}][qty]" value="{{ $row['qty'] ?? '' }}" placeholder="Qty" aria-label="Quantity">
        <button type="button" class="btn sm remove-row" aria-label="Remove line">✕</button>
      </div>
      @endforeach
    </div>
    <button type="button" class="btn sm" id="add-row">+ Add item</button>
    <label for="discount_percent">Discount %</label>
    <input type="text" inputmode="decimal" id="discount_percent" name="discount_percent" style="max-width:140px" value="{{ old('discount_percent', $invoice->discount_percent !== null ? (float) $invoice->discount_percent : '') }}">
    @if($steps)<p class="help">Limits: @foreach($steps as $step)from {{ $step['from'] + 0 }} crates/packs up to {{ $step['percent'] + 0 }}%{{ $loop->last ? '.' : '; ' }}@endforeach Retail customers get none.</p>@endif
    <table class="mini" aria-live="polite">
      <tr><td>Subtotal</td><td class="right" id="s-sub"></td></tr>
      <tr><td>Discount</td><td class="right" id="s-disc"></td></tr>
      <tr><td>{{ $tax['name'] ?? 'Tax' }} {{ (float) $tax['rate'] }}%{{ $tax['mode'] === 'inclusive' ? ' (included)' : '' }}</td><td class="right" id="s-tax"></td></tr>
      <tr><td><b>Total</b></td><td class="right"><b id="s-total"></b></td></tr>
    </table>
  @endif

  <div class="grid-2">
    <div><label for="due_date">Due date <span class="req">*</span></label><input type="date" id="due_date" name="due_date" value="{{ old('due_date', $invoice->due_date?->toDateString()) }}" min="{{ $full ? $today : $invoice->invoice_date->toDateString() }}" required></div>
    <div><label for="order_channel">Order channel</label><select id="order_channel" name="order_channel">
      @foreach($channels as $channel)<option @selected(old('order_channel', $invoice->order_channel) === $channel)>{{ $channel }}</option>@endforeach
    </select></div>
  </div>
  @if($full)
    <label for="delivery_address">Delivery address</label><input type="text" id="delivery_address" name="delivery_address" value="{{ old('delivery_address', $invoice->delivery_address) }}" maxlength="500">
    <p class="help">Leave empty if the customer collects at the warehouse.</p>
    @if($drivers->isNotEmpty())
      <label for="driver_id">Assigned driver</label><select id="driver_id" name="driver_id"><option value="">Not chosen yet</option>
        @foreach($drivers as $driver)<option value="{{ $driver->id }}" @selected(old('driver_id', $invoice->draft_driver_id) == $driver->id)>{{ $driver->label() }}</option>@endforeach
      </select>
    @endif
    <label for="terms">Terms on the delivery note</label><input type="text" id="terms" name="terms" value="{{ old('terms', $invoice->terms) }}" maxlength="500">
  @endif
  <label for="pay_to">Account to pay into</label>
  @if($accounts)
    <select id="pay_to" name="pay_to"><option value="">Show all accounts</option>
      @foreach($accounts as $label => $account)<option value="{{ $label }}" @selected(old('pay_to', $invoice->pay_to) === $label)>{{ $label }} · {{ $account['number'] }}</option>@endforeach
    </select>
    @can('settings.edit')<p class="help"><a href="{{ route('invoices.accounts') }}" target="_blank">Edit Payment Accounts</a></p>@endcan
  @else
    <p class="help">No bank details saved yet, so this invoice will not say where to pay.
      @can('settings.edit')<a href="{{ route('invoices.accounts') }}">Add Payment Accounts</a>@else Ask the owner to add them.@endcan</p>
  @endif
  <label for="notes">Notes</label><textarea id="notes" name="notes" rows="2" maxlength="1000">{{ old('notes', $invoice->notes) }}</textarea>

  @if($needsCode)
    <label for="auth_code">Authorization code (not needed for a draft)</label>
    <div class="invoice-row"><input type="text" id="auth_code" name="auth_code" autocomplete="off" maxlength="10"><button class="btn sm" formaction="{{ route('invoices.code') }}" formnovalidate>Email me a code</button></div>
  @endif

  <div class="actions">
    @if(! $invoice->exists)
      <button class="btn primary" name="action" value="issue">Create Invoice</button>
      <button class="btn" name="action" value="draft">Save as Draft</button>
    @else
      <button class="btn primary">Save</button>
    @endif
  </div>
</form>

@if($full)
<script>
(function () {
  var rows = document.getElementById('rows'), next = {{ count($rows) + 100 }};
  var rate = Math.round({{ (float) $tax['rate'] }} * 1000), inclusive = {{ $tax['mode'] === 'inclusive' ? 'true' : 'false' }};
  function money(k) { return '₦' + (k / 100).toLocaleString('en-NG', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function totals() {
    var sub = 0;
    rows.querySelectorAll('.invoice-row').forEach(function (row) {
      var opt = row.querySelector('select').selectedOptions[0];
      var qty = parseFloat(row.querySelector('input').value.replace(/[,\s]/g, '')) || 0;
      sub += Math.floor(((Number(opt.dataset.price) || 0) * Math.round(qty * 1000) + 500) / 1000);
    });
    var percent = Math.round((parseFloat(document.getElementById('discount_percent').value) || 0) * 100);
    var disc = Math.min(sub, Math.floor(sub * percent / 10000));
    document.getElementById('s-sub').textContent = money(sub);
    document.getElementById('s-disc').textContent = money(disc);
    sub -= disc;
    var tax = inclusive ? sub - Math.round(sub * 100000 / (100000 + rate)) : Math.round(sub * rate / 100000);
    document.getElementById('s-tax').textContent = money(tax);
    document.getElementById('s-total').textContent = money(inclusive ? sub : sub + tax);
  }
  document.getElementById('add-row').addEventListener('click', function () {
    var copy = rows.querySelector('.invoice-row').cloneNode(true), i = next++;
    copy.querySelector('select').name = 'items[' + i + '][what]';
    copy.querySelector('select').value = '';
    copy.querySelector('input').name = 'items[' + i + '][qty]';
    copy.querySelector('input').value = '';
    rows.appendChild(copy);
  });
  rows.addEventListener('click', function (e) {
    if (!e.target.classList.contains('remove-row')) return;
    var row = e.target.closest('.invoice-row');
    if (rows.children.length > 1) row.remove(); else { row.querySelector('select').value = ''; row.querySelector('input').value = ''; }
    totals();
  });
  rows.addEventListener('input', totals);
  document.getElementById('discount_percent').addEventListener('input', totals);
  rows.addEventListener('change', totals);
  // Offer the customer's own address; the box can be cleared for a collection.
  var customer = document.getElementById('customer_id'), oneTime = document.getElementById('one-time');
  function showOneTime() { oneTime.hidden = customer.value !== 'new'; }
  customer.addEventListener('change', function () {
    showOneTime();
    document.getElementById('delivery_address').value = this.value === 'new' ? document.getElementById('buyer_address').value : (this.selectedOptions[0].dataset.address || '');
  });
  document.getElementById('buyer_address').addEventListener('input', function () {
    if (customer.value === 'new') document.getElementById('delivery_address').value = this.value;
  });
  showOneTime();
  totals();
})();
</script>
@endif
@endsection
