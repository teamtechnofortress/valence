@extends('partials.document')
@section('title', 'Delivery note '.$note->number)
@section('back', route('delivery-notes.show', $note))
@section('meta')<h2>Delivery note</h2><div><b>{{ $note->number }}</b></div>@endsection
@section('body')
  @if($invoice->sale->status !== 'completed')<div class="stamp">{{ strtoupper($invoice->sale->status) }} — DO NOT DELIVER</div>@endif
  <table>
    <tbody>
      @include('delivery-notes._details')
      <tr><td class="muted">Customer</td><td>{{ $invoice->buyerName() }}{{ $invoice->buyerPhone() ? ' · '.$invoice->buyerPhone() : '' }}</td></tr>
    </tbody>
  </table>
  @include('delivery-notes._items')
  @if($invoice->customer_id)@include('crates._owed', ['customerId' => $invoice->customer_id])@endif
  <div class="sign"><div>Delivered by (name and signature)</div><div>Received by (name and signature)</div></div>
@endsection
