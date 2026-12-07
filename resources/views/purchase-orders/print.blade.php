@extends('partials.document', ['invoice' => $order])
@section('title', 'Purchase Order '.$order->number)
@section('back', route('purchase-orders.show', $order))
@section('meta')<h2>Purchase Order</h2><div><b>{{ $order->number }}</b></div><div>{{ fmt_date($order->order_date->toDateString().' 12:00') }}</div>@endsection
@section('body')
  <table><tbody>
    <tr><td class="muted">Order to</td><td>{{ $order->toName() }}{{ $order->supplier?->phone ? ' · '.$order->supplier->phone : '' }}</td></tr>
    @if($order->supplier?->address)<tr><td class="muted">Address</td><td>{{ $order->supplier->address }}</td></tr>@endif
    @if($order->expected_date)<tr><td class="muted">Expected delivery</td><td>{{ fmt_date($order->expected_date->toDateString().' 12:00') }}</td></tr>@endif
    <tr><td class="muted">Status</td><td>{{ \App\Models\PurchaseOrder::STATUSES[$order->status] }}</td></tr>
    @if($order->notes)<tr><td class="muted">Notes</td><td style="white-space:pre-line">{{ $order->notes }}</td></tr>@endif
  </tbody></table>
  @include('purchase-orders._items')
  <div class="sign"><div>Ordered by: {{ $order->user->name }}</div><div>Supplier's signature</div></div>
@endsection
