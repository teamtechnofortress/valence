@extends('layouts.app')
@section('title', 'Purchase Orders')
@section('content')
@php $day = fn ($d) => $d ? fmt_date($d->toDateString().' 12:00') : '—'; $user = auth()->user(); @endphp
<div class="page-head"><h1>Purchase Orders</h1>
  @can('purchase_orders.create')<a class="btn primary" href="{{ route('purchase-orders.create') }}">New Purchase Order</a>@endcan</div>

<nav class="tabs scroll-tabs" aria-label="Order status">
  <a href="{{ route('purchase-orders.index') }}" @class(['tab', 'active' => ! $status])>All ({{ $counts->sum() }})</a>
  @foreach(\App\Models\PurchaseOrder::STATUSES as $key => $label)
    <a href="{{ route('purchase-orders.index', ['status' => $key]) }}" @class(['tab', 'active' => $status === $key])>{{ $label }} ({{ $counts[$key] ?? 0 }})</a>
  @endforeach
</nav>

<div class="card table-scroll credit-list">
  <table>
    <thead><tr><th>Order</th><th>Date</th><th>Order to</th><th>Status</th><th class="right">Total</th><th>Expected</th><th></th></tr></thead>
    <tbody>
    @forelse($orders as $order)
      @php [$tone, $word] = $order->badge(); @endphp
      <tr>
        <td><a href="{{ route('purchase-orders.show', $order) }}"><b>{{ $order->number }}</b></a></td>
        <td>{{ $day($order->order_date) }}</td>
        <td>{{ $order->toName() }}@if($order->order_to === 'business')<div class="small muted">Another business</div>@endif</td>
        <td><span class="badge {{ $tone }}">{{ $word }}</span></td>
        <td class="right">{{ money($order->total) }}</td>
        <td>{{ $day($order->expected_date) }}</td>
        <td class="right">@if($order->canBeSupplied() && $user->hasPermission('purchase_orders.edit'))<a class="btn sm" href="{{ route('supplies.create', $order) }}">Send</a>@endif @if($order->canBeReceived() && $user->hasPermission('purchase_orders.receive'))<a class="btn sm" href="{{ route('purchase-orders.receive', $order) }}">Receive</a>@endif</td>
      </tr>
    @empty
      <tr><td colspan="7" class="muted" style="text-align:center;padding:24px">{{ $status ? 'No orders here.' : 'No purchase orders yet.' }}</td></tr>
    @endforelse
    </tbody>
  </table>
  @if($orders->hasPages())
  <div class="pager">
    <span class="muted small">{{ $orders->firstItem() }}–{{ $orders->lastItem() }} of {{ $orders->total() }}</span>
    @if($orders->previousPageUrl())<a class="btn sm" href="{{ $orders->previousPageUrl() }}">Previous</a>@endif
    @if($orders->nextPageUrl())<a class="btn sm" href="{{ $orders->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
</div>
@endsection
