@extends('layouts.app')
@section('title', 'Return to Supplier')
@section('content')
<div class="page-head"><h1>Return to Supplier · {{ $purchase->number }}</h1><a class="btn" href="{{ route('purchases.show', $purchase) }}">Back</a></div>
<div class="banner upgrade" style="max-width:760px">These drinks leave your stock and their value comes off what you owe {{ $purchase->supplier->name }}. If you have already paid for them, the supplier will owe you.</div>
@if($needsCode)<form method="POST" action="{{ route('purchases.code') }}">@csrf<button class="btn sm">Email me an authorization code</button></form>@endif
<form class="card" style="max-width:760px" method="POST" action="{{ route('purchases.return.store', $purchase) }}">@csrf
  <input type="hidden" name="token" value="{{ old('token', $token) }}">
  <div class="table-scroll"><table><thead><tr><th>Product</th><th>Bought</th><th>Can send back</th><th>Send back now</th></tr></thead><tbody>
    @foreach($purchase->items as $item)
      @php $left = round(min((float) $item->quantity, $item->received()) - (float) $item->returned_quantity, 3); @endphp
      <tr><td>{{ $item->name }}</td><td>{{ (float) $item->quantity }} × {{ $item->unitLabel() }}</td><td>{{ $left }}</td>
        <td>@if($left > 0)<input type="text" inputmode="decimal" name="qty[{{ $item->id }}]" value="{{ old('qty.'.$item->id) }}" aria-label="Quantity of {{ $item->name }} to send back" style="width:100px">@else — @endif</td></tr>
    @endforeach
  </tbody></table></div>
  <label for="reason">Reason <span class="req">*</span></label>
  <select id="reason" name="reason" required><option value="">Choose a reason</option>
    @foreach($reasons as $key => $label)<option value="{{ $key }}" @selected(old('reason') === $key)>{{ $label }}</option>@endforeach</select>
  <label for="note">Note</label><input type="text" id="note" name="note" value="{{ old('note') }}" maxlength="500">
  @if($needsCode)<label for="auth_code">Authorization code <span class="req">*</span></label><input type="text" id="auth_code" name="auth_code" required autocomplete="off">@endif
  <label class="inline"><input type="checkbox" name="confirm" value="1" required><span>The goods are leaving the warehouse.</span></label>
  <div class="actions"><button class="btn primary">Send Back</button><a class="btn" href="{{ route('purchases.show', $purchase) }}">Cancel</a></div>
</form>
@endsection
