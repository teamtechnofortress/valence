@extends('layouts.app')
@section('title', $supply->number)
@section('content')
@php [$tone, $word] = $supply->badge(); $day = fn ($d) => $d ? fmt_date($d->toDateString().' 12:00') : '—'; @endphp
<div class="page-head">
  <h1>{{ $supply->number }} <span class="badge {{ $tone }}">{{ $word }}</span></h1>
  <a class="btn" href="{{ route('supplies.incoming') }}">Back</a>
</div>

@if($supply->status === 'sent')<div class="banner info">No stock has been added yet. Count the goods, then accept.</div>
@elseif($supply->status === 'accepted')<div class="banner info">Accepted by {{ $supply->decider->name }} on {{ fmt_datetime($supply->decided_at) }} — the stock was added then.</div>
@else<div class="banner info">Rejected by {{ $supply->decider->name }} on {{ fmt_datetime($supply->decided_at) }}. No stock was added. Reason: {{ $supply->reject_reason }}</div>@endif

<div class="card" style="max-width:620px"><table><tbody>
  <tr><td class="muted">From</td><td>{{ $supply->from_name }}</td></tr>
  <tr><td class="muted">To</td><td>{{ $supply->store?->name ?? '—' }}</td></tr>
  <tr><td class="muted">Type</td><td>{{ \App\Models\Supply::TYPE }}</td></tr>
  <tr><td class="muted">Sent date</td><td>{{ $day($supply->sent_date) }}</td></tr>
  <tr><td class="muted">Sent by</td><td>{{ $supply->user->name }}</td></tr>
  <tr><td class="muted">Purchase order</td><td><a href="{{ route('purchase-orders.show', $supply->order) }}">{{ $supply->order->number }}</a></td></tr>
  <tr><td class="muted">Note</td><td style="white-space:pre-line">{{ $supply->note }}</td></tr>
</tbody></table></div>

<div class="card table-scroll">
  <h2>Items</h2>
  <table data-table="supply-items">
    <thead><tr><th>Product</th><th class="right">Quantity</th><th class="right">Unit cost</th><th class="right">Total</th><th>Batch</th><th>Expiry</th></tr></thead>
    <tbody>
    @foreach($supply->items as $item)
      <tr>
        <td>{{ $item->name }}</td>
        <td class="right">{{ (float) $item->quantity }} {{ $item->unit }}@if($item->units_per_bulk > 1)<div class="small muted">{{ (float) $item->base_units }} units</div>@endif</td>
        <td class="right">{{ money($item->unit_cost) }}</td>
        <td class="right">{{ money($item->line_total) }}</td>
        <td>{{ $item->batch_no ?? '—' }}</td>
        <td>{{ $day($item->expiry_date) }}</td>
      </tr>
    @endforeach
      <tr><td colspan="3"><b>Total</b></td><td class="right"><b>{{ money($supply->total) }}</b></td><td colspan="2"></td></tr>
    </tbody>
  </table>
</div>

@if($supply->status === 'sent')
  @can('purchase_orders.receive')
  <div class="card" style="max-width:620px">
    <h2>Accept</h2>
    <p class="help">Adds these quantities to stock. If anything is wrong, reject it and have it sent again with the right numbers.</p>
    <form method="POST" action="{{ route('supplies.accept', $supply) }}" onsubmit="return confirm('Accept {{ $supply->number }} and add the stock?')">@csrf<button class="btn primary">Accept and Add Stock</button></form>
    <h3 class="form-section">Reject</h3>
    <form method="POST" action="{{ route('supplies.reject', $supply) }}">@csrf
      <label for="reason">Reason <span class="req">*</span></label><input type="text" id="reason" name="reason" required maxlength="500" value="{{ old('reason') }}">
      <div class="actions"><button class="btn">Reject Supply</button></div>
    </form>
  </div>
  @endcan
@endif
@endsection
