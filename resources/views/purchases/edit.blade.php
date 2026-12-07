@extends('layouts.app')
@section('title', 'Edit '.$purchase->number)
@section('content')
<div class="page-head"><h1>Edit {{ $purchase->number }}</h1><a class="btn" href="{{ route('purchases.show', $purchase) }}">Back</a></div>
<div class="banner info" style="max-width:620px">The drinks are already in stock, so their quantities and costs cannot be changed here. To take drinks out, use Return to Supplier.</div>
<form class="card" style="max-width:620px" method="POST" action="{{ route('purchases.update', $purchase) }}">@csrf @method('PUT')
  <p class="muted">{{ $purchase->supplier->name }} · {{ money($purchase->total) }}</p>
  <label for="invoice_no">Supplier's invoice number</label><input type="text" id="invoice_no" name="invoice_no" value="{{ old('invoice_no', $purchase->invoice_no) }}" maxlength="100">
  <label for="due_date">Payment due date</label><input type="date" id="due_date" name="due_date" value="{{ old('due_date', $purchase->due_date?->toDateString()) }}" min="{{ $purchase->purchase_date->toDateString() }}">
  <label for="notes">Notes</label><textarea id="notes" name="notes" rows="3" maxlength="1000">{{ old('notes', $purchase->notes) }}</textarea>
  <div class="actions"><button class="btn primary">Save</button><a class="btn" href="{{ route('purchases.show', $purchase) }}">Cancel</a></div>
</form>
@endsection
