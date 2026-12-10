@extends('layouts.app')
@section('title', 'Record New Purchase')
@section('content')
<div class="page-head"><h1>Record New Purchase</h1><a class="btn" href="{{ route('purchases.index') }}">Back</a></div>
<div class="banner info">Saving adds these drinks to stock straight away. Record a purchase only when the goods have arrived.</div>

<form class="card" method="POST" action="{{ route('purchases.store') }}" enctype="multipart/form-data">@csrf
  <input type="hidden" name="token" value="{{ old('token', $token) }}">
  <div class="grid-2">
    <div><label for="supplier_id">Supplier <span class="req">*</span></label>
      <select id="supplier_id" name="supplier_id" required><option value="">Choose the supplier</option>
        @foreach($suppliers as $s)<option value="{{ $s->id }}" @selected($supplierId === $s->id)>{{ $s->name }}</option>@endforeach</select>
      @if($suppliers->isEmpty())<p class="help">Add the supplier under <a href="{{ route('suppliers.create') }}">Suppliers</a> first.</p>@endif</div>
    <div><label for="invoice_no">Supplier's invoice number</label><input type="text" id="invoice_no" name="invoice_no" value="{{ old('invoice_no') }}" maxlength="100" placeholder="Left blank, one is made for you"></div>
    <div><label for="purchase_date">Purchase date <span class="req">*</span></label><input type="date" id="purchase_date" name="purchase_date" value="{{ old('purchase_date', $today) }}" max="{{ $today }}" required></div>
    <div><label for="due_date">Payment due date</label><input type="date" id="due_date" name="due_date" value="{{ old('due_date') }}"></div>
  </div>

  <h3 class="form-section">Products</h3>
  @if($choices === [])<p class="help">Add your drinks under <a href="{{ route('products.index') }}">Products</a> first.</p>@endif
  @include('purchases._lines', ['paperwork' => true])

  <h3 class="form-section">Payment</h3>
  @foreach(['full' => 'Full Payment', 'partial' => 'Partial', 'none' => 'Not Paid'] as $key => $label)
    <label class="inline"><input type="radio" name="payment" value="{{ $key }}" required @checked(old('payment') === $key)><span>{{ $label }}</span></label>
  @endforeach
  <div id="paying">
    <div class="grid-2">
      <div id="part"><label for="amount">Amount paid (₦) <span class="req">*</span></label><input type="text" inputmode="decimal" id="amount" name="amount" value="{{ old('amount') }}"></div>
      <div><label for="method">Paid by</label><select id="method" name="method">@foreach($tenders as $t)<option @selected(old('method') === $t)>{{ $t }}</option>@endforeach</select></div>
      <div><label for="reference">Reference</label><input type="text" id="reference" name="reference" value="{{ old('reference') }}" maxlength="100" placeholder="e.g. transfer number"></div>
    </div>
    @if($hasTill)@include('purchases._till', ['label' => 'This cash came out of the till'])@endif
  </div>

  <label for="invoice_files">Supplier's invoice (photo or PDF)</label>
  <input type="file" id="invoice_files" name="invoice_files[]" accept="image/jpeg,image/png,image/webp,application/pdf" multiple>
  <p class="help">Kept with this purchase so you can look at it later. You can also add it afterwards.</p>

  <label for="notes">Notes</label><textarea id="notes" name="notes" rows="2" maxlength="1000">{{ old('notes') }}</textarea>
  @if($needsCode)
    <label for="auth_code">Authorization code <span class="req">*</span></label>
    <div class="invoice-row"><input type="text" id="auth_code" name="auth_code" required maxlength="10" autocomplete="off" style="width:160px"><button class="btn sm" formaction="{{ route('purchases.code') }}" formnovalidate>Email me a code</button></div>
  @endif
  <div class="actions"><button class="btn primary">Save Purchase</button><a class="btn" href="{{ route('purchases.index') }}">Cancel</a></div>
</form>

<script>
(function () {
  function payment() {
    var chosen = document.querySelector('input[name=payment]:checked');
    document.getElementById('paying').hidden = !chosen || chosen.value === 'none';
    document.getElementById('part').hidden = !chosen || chosen.value !== 'partial';
  }
  document.querySelectorAll('input[name=payment]').forEach(function (r) { r.addEventListener('change', payment); });
  payment();
})();
</script>
@endsection
