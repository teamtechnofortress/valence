<table class="pur-items">
  <thead><tr><th>Product</th><th>Qty Inv.</th><th>Qty Rcvd</th><th>Expiry</th></tr></thead>
  <tbody>
  @foreach($purchase->items as $item)
    <tr>
      <td>{{ $item->name }}</td>
      <td>{{ (float) $item->quantity }}@if((float) $item->returned_quantity > 0)<div class="small muted">{{ (float) $item->returned_quantity }} sent back</div>@endif</td>
      <td>{{ $item->received() }}@if($item->received() != (float) $item->quantity)<div class="small muted">{{ $item->received() < (float) $item->quantity ? 'Short by '.round((float) $item->quantity - $item->received(), 3) : 'Over by '.round($item->received() - (float) $item->quantity, 3) }}</div>@endif</td>
      <td>{{ $item->expiry_date ? fmt_date($item->expiry_date->toDateString().' 12:00') : '—' }}</td>
    </tr>
  @endforeach
  </tbody>
</table>
@php $ours = $purchase->ourRecords(); @endphp
<table class="mini" style="max-width:360px;margin-left:auto">
  <tr><td>Total quantity (Qty Inv.)</td><td class="right" data-figure="quantity">{{ (float) $purchase->items->sum(fn ($i) => (float) $i->quantity) }}</td></tr>
</table>
<div class="ours" id="our-records" style="max-width:360px;margin-top:12px">
<div class="ours-title">Our Records</div>
<table class="mini">
  <tr><td>Total Qty Rcvd</td><td class="right" data-figure="received">{{ $ours['quantity'] }}</td></tr>
</table>
</div>
