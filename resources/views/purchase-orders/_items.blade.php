@php
  $received = $order->items->contains(fn ($i) => $i->received_quantity !== null);
  $waiting = $order->status === 'partial';
@endphp
<table>
  <thead><tr><th>Product</th><th>Ordered</th>@if($received)<th>Received</th>@endif @if($waiting)<th>Still to come</th>@endif<th class="right">Cost each</th><th class="right">Line total</th></tr></thead>
  <tbody>
  @foreach($order->items as $item)
    <tr>
      <td>{{ $item->name }}</td>
      <td>{{ (float) $item->quantity }} × {{ $item->unitLabel() }}</td>
      @if($received)<td data-figure="received">{{ (float) $item->received_quantity }}</td>@endif
      @if($waiting)<td data-figure="remaining">{{ $item->remaining() }}</td>@endif
      <td class="right">{{ money($item->unit_cost) }}</td>
      <td class="right">{{ money($item->line_total) }}</td>
    </tr>
  @endforeach
  </tbody>
</table>
<table class="mini" style="max-width:360px;margin-left:auto">
  <tr><td>Subtotal</td><td class="right">{{ money($order->subtotal) }}</td></tr>
  <tr><td>Tax {{ (float) $order->tax_rate }}%</td><td class="right">{{ money($order->tax) }}</td></tr>
  <tr><td><b>Order total</b></td><td class="right"><b data-figure="total">{{ money($order->total) }}</b></td></tr>
</table>
