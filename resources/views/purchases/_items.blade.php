<table>
  <thead><tr><th>Product</th><th>Quantity</th><th class="right">Cost each</th><th class="right">Selling price</th><th>Batch</th><th>Expiry</th><th class="right">Line total</th></tr></thead>
  <tbody>
  @foreach($purchase->items as $item)
    <tr>
      <td>{{ $item->name }}</td>
      <td>{{ (float) $item->quantity }} × {{ $item->unitLabel() }}@if((float) $item->returned_quantity > 0)<div class="small muted">{{ (float) $item->returned_quantity }} sent back</div>@endif</td>
      <td class="right">{{ money($item->unit_cost) }}</td>
      <td class="right">{{ money($item->selling_price) }}</td>
      <td>{{ $item->batch_no ?? '—' }}</td>
      <td>{{ $item->expiry_date ? fmt_date($item->expiry_date->toDateString().' 12:00') : '—' }}</td>
      <td class="right">{{ money($item->line_total) }}</td>
    </tr>
  @endforeach
  </tbody>
</table>
<table class="mini" style="max-width:360px;margin-left:auto">
  <tr><td>Subtotal</td><td class="right">{{ money($purchase->subtotal) }}</td></tr>
  <tr><td>Tax {{ (float) $purchase->tax_rate }}%</td><td class="right">{{ money($purchase->tax) }}</td></tr>
  <tr><td><b>Total</b></td><td class="right"><b data-figure="total">{{ money($purchase->total) }}</b></td></tr>
  @if($purchase->returned_total)<tr><td>Less goods sent back</td><td class="right">-{{ money($purchase->returned_total) }}</td></tr>@endif
  <tr><td>Amount paid</td><td class="right" data-figure="paid">{{ money($purchase->amount_paid) }}</td></tr>
  <tr><td><b>{{ $purchase->balance() < 0 ? 'Supplier owes you' : 'Balance due' }}</b></td><td class="right"><b data-figure="balance">{{ money(abs($purchase->balance())) }}</b></td></tr>
</table>
