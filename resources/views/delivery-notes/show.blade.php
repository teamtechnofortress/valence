@extends('layouts.app')
@section('title', $note->number)
@section('content')
@php
  $user = auth()->user();
  $stopped = $invoice->sale->status !== 'completed';
  $share = "{$business->name}\nDelivery note {$note->number}\nLPO: {$invoice->number}\n{$invoice->buyerName()}\n"
      .$invoice->sale->items->map(fn ($i) => (float) $i->quantity.' × '.$i->name.($i->bulk_unit ? " ({$i->bulk_unit})" : ''))->implode("\n")
      ."\nDeliver to: ".($note->delivery_address ?: 'Collected at the warehouse')
      .($invoice->sale->delivery?->driverName() ? "\nDriver: ".$invoice->sale->delivery->driverName().($invoice->sale->delivery->vehicleName() ? ' — '.$invoice->sale->delivery->vehicleName() : '') : '');
@endphp
<div class="page-head">
  <h1>{{ $note->number }}</h1>
  <div class="head-actions">
    <a class="btn" href="{{ route('invoices.show', $invoice) }}">Back to invoice</a>
    <a class="btn" href="{{ route('delivery-notes.print', $note) }}" target="_blank">Print / PDF</a>
    @include('partials.share', ['pdf' => route('delivery-notes.print', $note).'?pdf=1', 'name' => 'Delivery note '.$note->number.'.pdf', 'text' => $share, 'phone' => $invoice->buyerPhone()])
  </div>
</div>
@if($stopped)<div class="banner error">The invoice is {{ $invoice->sale->status }}. Do not deliver on this note.</div>@endif

<div class="card"><table><tbody>
  @include('delivery-notes._details')
  <tr><td class="muted">{{ $invoice->isOneTime() ? 'One-time customer' : \App\Models\Customer::TYPES[$invoice->customer->type] }}</td><td>{{ $invoice->buyerName() }}{{ $invoice->buyerPhone() ? ' · '.$invoice->buyerPhone() : '' }}</td></tr>
</tbody></table></div>

<div class="card table-scroll"><h2>Items</h2>@include('delivery-notes._items')
  @if($invoice->customer_id)@include('crates._owed', ['customerId' => $invoice->customer_id])@endif</div>

@if($user->hasPermission('invoices.edit'))
<form class="card" style="max-width:620px" method="POST" action="{{ route('delivery-notes.update', $note) }}">@csrf @method('PUT')
  <h2>Edit</h2>
  <label for="delivery_address">Delivery address</label><input type="text" id="delivery_address" name="delivery_address" value="{{ old('delivery_address', $note->delivery_address) }}" maxlength="500">
  <p class="help">Leave empty if the customer collects at the warehouse.</p>
  <label for="terms">Terms</label><input type="text" id="terms" name="terms" value="{{ old('terms', $note->terms) }}" maxlength="500">
  <div class="actions"><button class="btn primary">Save</button></div>
</form>
@endif
@if($user->hasPermission('invoices.delete'))
<form method="POST" action="{{ route('delivery-notes.destroy', $note) }}" onsubmit="return confirm('Delete {{ $note->number }}?')">@csrf @method('DELETE')<button class="btn danger">Delete Delivery Note</button></form>
@endif
@endsection
