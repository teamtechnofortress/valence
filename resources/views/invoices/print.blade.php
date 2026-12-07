@extends('partials.document')
@section('title', 'Invoice '.$invoice->number)
@section('back', route('invoices.show', $invoice))
@section('business-extra')@if($taxId)<div>TIN: {{ $taxId }}</div>@endif @endsection
@section('meta')
  @php $day = fn ($date) => fmt_date($date->toDateString().' 12:00'); @endphp
  <h2>{{ $invoice->isDraft() ? 'Draft invoice' : 'Invoice' }}</h2>
  <div><b>{{ $invoice->number }}</b></div>
  <div>Date: {{ $day($invoice->invoice_date) }}</div>
  <div>Due: {{ $day($invoice->due_date) }}</div>
  @if($invoice->deliveryNote)<div>Delivery note: {{ $invoice->deliveryNote->number }}</div>@endif
@endsection
@section('body')
  @if($invoice->isDraft())<div class="stamp">DRAFT — NOT YET ISSUED</div>
  @elseif($invoice->sale->status !== 'completed')<div class="stamp">{{ strtoupper($invoice->sale->status) }}</div>@endif
  <p><span class="muted">Bill to</span><br><b>{{ $invoice->customer->name }}</b>
    @if($invoice->customer->address)<br>{{ $invoice->customer->address }}@endif
    @if($invoice->customer->phone)<br>{{ $invoice->customer->phone }}@endif</p>
  @include('invoices._lines')
  @include('crates._owed', ['customerId' => $invoice->customer_id])
  @if($invoice->notes)<p style="white-space:pre-line">{{ $invoice->notes }}</p>@endif
  @if($instructions)<footer><b>Payment instructions</b>
{{ $instructions }}</footer>@endif
@endsection
