@extends('partials.document', ['invoice' => $purchase])
@section('title', 'Purchase '.$purchase->number)
@section('back', route('purchases.show', $purchase))
@section('meta')<h2>Purchase</h2><div><b>{{ $purchase->number }}</b></div><div>{{ fmt_date($purchase->purchase_date->toDateString().' 12:00') }}</div>@endsection
@section('body')
  <table><tbody>
    <tr><td class="muted">Supplier</td><td>{{ $purchase->supplier->name }}{{ $purchase->supplier->phone ? ' · '.$purchase->supplier->phone : '' }}</td></tr>
    @if($purchase->supplier->address)<tr><td class="muted">Address</td><td>{{ $purchase->supplier->address }}</td></tr>@endif
    <tr><td class="muted">Supplier's invoice</td><td>{{ $purchase->invoice_no }}</td></tr>
  </tbody></table>
  @include('purchases._items')
@endsection
