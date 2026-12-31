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

  {{-- The goods are paid for before they are delivered, and no prices are entered, so payments are not recorded: every purchase is saved as Paid. --}}
  <input type="hidden" name="payment" value="paid">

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


@endsection
