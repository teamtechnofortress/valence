@extends('layouts.app')
@section('title', $order->number)
@section('content')
@php
  [$tone, $word] = $order->badge();
  $day = fn ($d) => $d ? fmt_date($d->toDateString().' 12:00') : '—';
  $user = auth()->user();
  $share = "{$order->toName()}\nPurchase order {$order->number}\n"
      .$order->items->map(fn ($i) => (float) $i->quantity.' × '.$i->name.' ('.$i->unitLabel().') — '.money($i->line_total))->implode("\n")
      ."\nTotal: ".money($order->total)."\nDate: ".$day($order->created_at);
@endphp
<div class="page-head">
  <h1>{{ $order->number }} <span class="badge {{ $tone }}">{{ $word }}</span></h1>
  <div class="head-actions">
    <a class="btn" href="{{ route('purchase-orders.index') }}">Back</a>
    <a class="btn" href="{{ route('purchase-orders.print', $order) }}" target="_blank">Print PDF</a>
    @include('partials.share', ['pdf' => route('purchase-orders.print', $order).'?pdf=1', 'name' => 'Purchase order '.$order->number.'.pdf', 'text' => $share, 'phone' => $order->supplier?->phone])
    @if($order->canBeSupplied() && $user->hasPermission('purchase_orders.edit'))<a class="btn primary" href="{{ route('supplies.create', $order) }}">Send from Warehouse</a>@endif
    @if($order->canBeReceived() && $user->hasPermission('purchase_orders.edit'))<a class="btn" href="{{ route('purchase-orders.edit', $order) }}">Edit</a>@endif
    @if($order->canBeReceived() && $user->hasPermission('purchase_orders.receive'))<a class="btn primary" href="{{ route('purchase-orders.receive', $order) }}">{{ $order->status === 'partial' ? 'Receive the rest' : 'Receive / Process into Purchase' }}</a>@endif
  </div>
</div>

@php $supply = $order->order_to === 'warehouse' ? $order->supplies()->latest('id')->first() : null; @endphp
@if($supply && $supply->status === 'accepted')
  <div class="banner info">Received through Incoming Supply <a href="{{ route('supplies.show', $supply) }}"><b>{{ $supply->number }}</b></a> — the stock was added when it was accepted.</div>
@elseif($supply && $supply->status === 'sent')
  <div class="banner info">Sent from the warehouse as <a href="{{ route('supplies.show', $supply) }}"><b>{{ $supply->number }}</b></a>. No stock is added until it is accepted.</div>
@elseif($order->purchases->isNotEmpty())
  <div class="banner info">Received as
    @foreach($order->purchases->sortBy('id') as $purchase)
      @can('purchases.view')<a href="{{ route('purchases.show', $purchase) }}"><b>{{ $purchase->number }}</b></a>@else<b>{{ $purchase->number }}</b>@endcan
      ({{ $day($purchase->purchase_date) }}){{ $loop->last ? '' : ',' }}
    @endforeach
    — the stock was added then.@if($order->status === 'partial') The order stays open until the rest arrives.@endif</div>
@else
  <div class="banner info">No stock has been added for this order.{{ $order->order_to === 'warehouse' ? ' A warehouse order comes in through Incoming Supply.' : '' }}@if($supply) The last one, <a href="{{ route('supplies.show', $supply) }}">{{ $supply->number }}</a>, was rejected.@endif</div>
@endif

<div class="card" style="max-width:620px"><table><tbody>
  <tr><td class="muted">Order to</td><td>{{ \App\Models\PurchaseOrder::ORDER_TO[$order->order_to] }}@if($order->supplier) — {{ $order->supplier->name }}@endif</td></tr>
  <tr><td class="muted">Order date</td><td>{{ $day($order->order_date) }}</td></tr>
  <tr><td class="muted">Expected delivery</td><td>{{ $day($order->expected_date) }}</td></tr>
  <tr><td class="muted">Created by</td><td>{{ $order->user->name }}</td></tr>
  @if($order->notes)<tr><td class="muted">Notes</td><td style="white-space:pre-line">{{ $order->notes }}</td></tr>@endif
</tbody></table></div>

<div class="card table-scroll"><h2>Order items</h2>@include('purchase-orders._items')</div>

@if($order->moves() !== [] && $user->hasPermission('purchase_orders.edit'))
<div class="card" style="max-width:620px">
  <h2>Update status</h2>
  <p class="help">{{ $order->status === 'partial' ? 'Close the order only if the rest is not coming.' : 'Declined and Cancelled are final.' }}</p>
  <div class="head-actions">
    @foreach($order->moves() as $move)
      <form method="POST" action="{{ route('purchase-orders.status', $order) }}"
        @if(in_array($move, ['declined', 'cancelled', 'closed'])) onsubmit="return confirm('Mark {{ $order->number }} as {{ \App\Models\PurchaseOrder::STATUSES[$move] }}? This cannot be undone.')" @endif>
        @csrf<input type="hidden" name="status" value="{{ $move }}"><button class="btn">Mark {{ \App\Models\PurchaseOrder::STATUSES[$move] }}</button></form>
    @endforeach
  </div>
</div>
@endif
@endsection
