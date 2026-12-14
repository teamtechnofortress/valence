<table>
  <thead><tr><th>Product</th><th>Qty Inv.</th><th>Qty Rcvd</th><th class="right">Cost each</th><th class="right">Promo each</th><th class="right">Excise Tax Nig. each</th><th class="right">Selling price</th><th>Batch</th><th>Expiry</th><th class="right">Line total</th></tr></thead>
  <tbody>
  @foreach($purchase->items as $item)
    <tr>
      <td>{{ $item->name }}</td>
      <td>{{ (float) $item->quantity }} × {{ $item->unitLabel() }}@if((float) $item->returned_quantity > 0)<div class="small muted">{{ (float) $item->returned_quantity }} sent back</div>@endif</td>
      <td>{{ $item->received() }}@if($item->received() != (float) $item->quantity) <span class="badge bad">{{ $item->received() < (float) $item->quantity ? 'Short by '.round((float) $item->quantity - $item->received(), 3) : 'Over by '.round($item->received() - (float) $item->quantity, 3) }}</span>@endif</td>
      <td class="right">{{ money($item->unit_cost) }}</td>
      <td class="right">{{ $item->promo > 0 ? '-'.money($item->promo) : '—' }}</td>
      <td class="right">{{ money($item->excise_each) }}</td>
      <td class="right">{{ money($item->selling_price) }}</td>
      <td>{{ $item->batch_no ?? '—' }}</td>
      <td>{{ $item->expiry_date ? fmt_date($item->expiry_date->toDateString().' 12:00') : '—' }}</td>
      <td class="right">{{ money($item->line_total) }}</td>
    </tr>
  @endforeach
  </tbody>
</table>
<table class="mini" style="max-width:360px;margin-left:auto">
  <tr><td>Total quantity (Qty Inv.)</td><td class="right" data-figure="quantity">{{ (float) $purchase->items->sum(fn ($i) => (float) $i->quantity) }}</td></tr>
  <tr><td>Total Rebate Value Base</td><td class="right">{{ money($purchase->subtotal) }}</td></tr>
  <tr><td>Excise Duty</td><td class="right">{{ money($purchase->excise) }}</td></tr>
  <tr><td>VAT Base</td><td class="right">{{ money($purchase->subtotal + $purchase->excise) }}</td></tr>
  <tr><td>VAT Amount ({{ (float) $purchase->tax_rate }}%)</td><td class="right">{{ money($purchase->tax) }}</td></tr>
  <tr><td>WHT</td><td class="right">0%</td></tr>
  <tr><td>WHT Base</td><td class="right">{{ money(0) }}</td></tr>
  <tr><td>WHT Amount</td><td class="right">{{ money(0) }}</td></tr>
  <tr><td><b>Total Value with VAT, Excise &amp; WHT</b></td><td class="right"><b data-figure="total">{{ money($purchase->total) }}</b></td></tr>
  @if($purchase->returned_total)<tr><td>Less goods sent back</td><td class="right">-{{ money($purchase->returned_total) }}</td></tr>@endif
  <tr><td>Amount paid</td><td class="right" data-figure="paid">{{ money($purchase->amount_paid) }}</td></tr>
  <tr><td><b>{{ $purchase->balance() < 0 ? 'Supplier owes you' : 'Balance due' }}</b></td><td class="right"><b data-figure="balance">{{ money(abs($purchase->balance())) }}</b></td></tr>
</table>
@php $ours = $purchase->ourRecords(); @endphp
<div class="ours" id="our-records" style="max-width:360px;margin-top:12px">
<div class="ours-title">Our Records</div>
<table class="mini">
  <tr><td>Total Qty Rcvd</td><td class="right" data-figure="received">{{ $ours['quantity'] }}</td></tr>
  <tr><td>Total Value of Qty Rcvd</td><td class="right" data-figure="ours">{{ money($ours['total']) }}</td></tr>
  <tr><td><b>Refund expected from Supplier</b></td><td class="right"><b data-figure="refund">{{ money($ours['refund']) }}</b></td></tr>
</table>
</div>
