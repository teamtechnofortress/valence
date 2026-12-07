@extends('layouts.app')
@section('title', 'Record Damaged Stock')
@section('content')
<div class="page-head"><h1>Record Damaged Stock</h1><a class="btn" href="{{ route('products.index') }}">Back</a></div>
<div class="banner info">{{ $approver ? 'These drinks leave sellable stock as soon as you save.' : 'These drinks leave sellable stock when the owner or manager approves this.' }} A record cannot be edited or deleted. For a customer's damaged drinks, use Returns instead — it records them here itself.</div>

<form class="card" method="POST" action="{{ route('damaged.store') }}" style="max-width:620px">@csrf
  <input type="hidden" name="token" value="{{ old('token', $token) }}">
  <label for="what">Product <span class="req">*</span></label>
  <select id="what" name="what" required><option value="">Choose a product</option>
    @foreach($choices as $key => $choice)<option value="{{ $key }}" @selected(old('what') === $key)>{{ $choice['label'] }}</option>@endforeach</select>
  <div class="grid-2">
    <div><label for="qty">Quantity damaged <span class="req">*</span></label><input type="text" inputmode="decimal" id="qty" name="qty" value="{{ old('qty') }}" required></div>
    <div><label for="damaged_on">Date <span class="req">*</span></label><input type="date" id="damaged_on" name="damaged_on" value="{{ old('damaged_on', $today) }}" max="{{ $today }}" required></div>
  </div>
  <label for="reason">Reason <span class="req">*</span></label>
  <select id="reason" name="reason" required><option value="">Choose a reason</option>
    @foreach(\App\Models\DamagedStock::REASONS as $key => $label)<option value="{{ $key }}" @selected(old('reason') === $key)>{{ $label }}</option>@endforeach</select>
  <label for="note">Note</label><input type="text" id="note" name="note" maxlength="500" value="{{ old('note') }}">
  <label class="inline"><input type="checkbox" name="confirm" value="1" required><span>These cannot be sold.</span></label>
  <div class="actions"><button class="btn primary">{{ $approver ? 'Remove from stock' : 'Send for approval' }}</button><a class="btn" href="{{ route('products.index') }}">Cancel</a></div>
</form>
@endsection
