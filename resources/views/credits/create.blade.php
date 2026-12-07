@extends('layouts.app')
@section('title', 'Record a Debt')
@section('content')
<div class="page-head"><h1>Record a Debt (No Sale)</h1><a class="btn" href="{{ route('credits.index') }}">Back</a></div>
<div class="banner upgrade" style="max-width:620px"><b>This is not a sale.</b> Nothing leaves stock, and it is never counted as revenue or profit. To sell drinks on credit, use New Sale.</div>
<form class="card" style="max-width:620px" method="POST" action="{{ route('credits.debts.store') }}">@csrf
  <input type="hidden" name="token" value="{{ old('token', $token) }}">
  <label for="customer_id">Customer <span class="req">*</span></label>
  <select id="customer_id" name="customer_id" required><option value="">Choose who owes</option>
    @foreach($customers as $c)<option value="{{ $c->id }}" @selected(old('customer_id') == $c->id)>{{ $c->name }}{{ $c->isSalesman() ? ' (salesman)' : '' }}{{ $c->phone ? ' · '.$c->phone : '' }}</option>@endforeach
  </select>
  @if($customers->isEmpty())<p class="help">Add the person under <a href="{{ route('customers.create') }}">Customers</a> first.</p>@endif
  <div class="grid-2">
    <div><label for="amount">Amount owed (₦) <span class="req">*</span></label><input type="text" inputmode="decimal" id="amount" name="amount" value="{{ old('amount') }}" required autocomplete="off"></div>
    <div><label for="paid">Already paid (₦)</label><input type="text" inputmode="decimal" id="paid" name="paid" value="{{ old('paid') }}" autocomplete="off"></div>
  </div>
  <label for="started_on">Date started</label><input type="date" id="started_on" name="started_on" value="{{ old('started_on', $today) }}" max="{{ $today }}" required>
  <p class="help">It falls due {{ $term }} days after this date.</p>
  <label for="description">What was it for?</label><input type="text" id="description" name="description" value="{{ old('description') }}" maxlength="255">
  <label for="notes">Notes</label><textarea id="notes" name="notes" rows="3" maxlength="1000">{{ old('notes') }}</textarea>
  <table class="mini" id="debt-summary" aria-live="polite">
    <tr><td>Owed</td><td class="right" data-sum="owed">₦0.00</td></tr>
    <tr><td>Paid</td><td class="right" data-sum="paid">₦0.00</td></tr>
    <tr><td><b>Outstanding</b></td><td class="right"><b data-sum="left">₦0.00</b></td></tr>
  </table>
  <div class="actions"><button class="btn primary">Save Debt</button></div>
</form>
<script>
(function () {
  var owed = document.getElementById('amount'), paid = document.getElementById('paid');
  function num(el) { var n = parseFloat(el.value.replace(/[₦,\s]/g, '')); return n > 0 ? n : 0; }
  function show(key, n) { document.querySelector('[data-sum="' + key + '"]').textContent = '₦' + n.toLocaleString('en-NG', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function draw() { show('owed', num(owed)); show('paid', num(paid)); show('left', Math.max(0, num(owed) - num(paid))); }
  owed.addEventListener('input', draw); paid.addEventListener('input', draw); draw();
})();
</script>
@endsection
