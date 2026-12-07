@extends('layouts.app')
@section('title', 'Receive '.$order->number)
@section('content')
<div class="page-head"><h1>Receive · {{ $order->number }}</h1><a class="btn" href="{{ route('purchase-orders.show', $order) }}">Back</a></div>
<div class="banner info">Enter what actually arrived from {{ $order->toName() }} this time. Put 0 for items that did not come. Confirming creates a purchase and adds the stock. A changed unit cost becomes the product's new cost price; selling prices stay the same. The order stays open until everything has arrived.</div>

@if($needsCode)<form method="POST" action="{{ route('purchase-orders.code') }}">@csrf<button class="btn sm">Email me an authorization code</button></form>@endif
<form class="card" method="POST" action="{{ route('purchase-orders.receive.store', $order) }}">@csrf
  <input type="hidden" name="token" value="{{ old('token', $token) }}">
  <div id="lines" data-tax="{{ (float) $order->tax_rate }}">
  @foreach($order->items as $item)
    <div class="purchase-row receive">
      <div class="what"><label>Product</label><output>{{ $item->name }} — {{ $item->unitLabel() }}</output></div>
      <div class="num"><label>Ordered</label><output>{{ (float) $item->quantity }}</output></div>
      @if($order->status === 'partial')<div class="num"><label>Came before</label><output>{{ (float) $item->received_quantity }}</output></div>@endif
      <div class="num"><label for="qty-{{ $item->id }}">Received</label><input type="text" inputmode="decimal" id="qty-{{ $item->id }}" name="qty[{{ $item->id }}]" data-field="qty" value="{{ old('qty.'.$item->id, $item->remaining()) }}" required></div>
      <div class="num wide"><label for="cost-{{ $item->id }}">Unit cost (₦)</label><input type="text" inputmode="decimal" id="cost-{{ $item->id }}" name="cost[{{ $item->id }}]" data-field="cost" value="{{ old('cost.'.$item->id, \App\Support\Money::toInput($item->unit_cost)) }}"></div>
      <div class="num wide"><label for="batch-{{ $item->id }}">Batch number</label><input type="text" id="batch-{{ $item->id }}" name="batch_no[{{ $item->id }}]" value="{{ old('batch_no.'.$item->id) }}" maxlength="60" placeholder="{{ $trackBatches ? 'Auto' : 'Optional' }}"></div>
      @if($trackExpiry)<div class="date"><label for="expiry-{{ $item->id }}">Expiry date @if($requireExpiry)<span class="req">*</span>@endif</label><input type="date" id="expiry-{{ $item->id }}" name="expiry_date[{{ $item->id }}]" value="{{ old('expiry_date.'.$item->id) }}"></div>@endif
      <div class="line"><label>Line total</label><output data-line></output></div>
    </div>
  @endforeach
  </div>
  <div class="purchase-totals">
    <table class="mini" aria-live="polite">
      <tr><td>Subtotal</td><td class="right" id="s-sub"></td></tr>
      <tr><td>Tax {{ (float) $order->tax_rate }}%</td><td class="right" id="s-tax"></td></tr>
      <tr><td><b>Total</b></td><td class="right"><b id="s-total"></b></td></tr>
    </table>
  </div>

  <h3 class="form-section">Purchase details</h3>
  <div class="grid-2">
    <div><label for="invoice_no">Supplier invoice number</label><input type="text" id="invoice_no" name="invoice_no" value="{{ old('invoice_no') }}" maxlength="100" placeholder="Left blank, one is made for you"></div>
    <div><label for="purchase_date">Received date <span class="req">*</span></label><input type="date" id="purchase_date" name="purchase_date" value="{{ old('purchase_date', $today) }}" min="{{ $order->order_date->toDateString() }}" max="{{ $today }}" required></div>
    <div><label for="due_date">Payment due date</label><input type="date" id="due_date" name="due_date" value="{{ old('due_date') }}"></div>
  </div>
  <label for="notes">Notes</label><textarea id="notes" name="notes" rows="2" maxlength="1000">{{ old('notes', $order->notes) }}</textarea>
  @if($needsCode)<label for="auth_code">Authorization code <span class="req">*</span></label><input type="text" id="auth_code" name="auth_code" required maxlength="10" autocomplete="off" style="width:160px">@endif
  <p class="help">The purchase is saved as Not Paid. Record any payment on the purchase afterwards.</p>
  <div class="actions"><button class="btn primary">Confirm Receipt</button><a class="btn" href="{{ route('purchase-orders.show', $order) }}">Cancel</a></div>
</form>

<script>
(function () {
  var lines = document.getElementById('lines');
  function money(k) { return '₦' + (k / 100).toLocaleString('en-NG', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function num(v) { return parseFloat(String(v).replace(/[,₦\s]/g, '')) || 0; }
  function totals() {
    var sub = 0;
    lines.querySelectorAll('.purchase-row').forEach(function (row) {
      var line = Math.floor((Math.round(num(row.querySelector('[data-field=cost]').value) * 100) * Math.round(num(row.querySelector('[data-field=qty]').value) * 1000) + 500) / 1000);
      sub += line;
      row.querySelector('[data-line]').textContent = money(line);
    });
    var tax = Math.round(sub * Math.round(Number(lines.dataset.tax) * 1000) / 100000);
    document.getElementById('s-sub').textContent = money(sub);
    document.getElementById('s-tax').textContent = money(tax);
    document.getElementById('s-total').textContent = money(sub + tax);
  }
  lines.addEventListener('input', totals);
  totals();
})();
</script>
@endsection
