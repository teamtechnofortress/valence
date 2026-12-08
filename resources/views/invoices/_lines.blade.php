@php $qty = fn ($q) => rtrim(rtrim(number_format((float) $q, 3, '.', ''), '0'), '.'); @endphp
<table>
  <thead><tr><th>Item</th><th class="right">Qty</th><th class="right">Price</th><th class="right">Amount</th></tr></thead>
  <tbody>
  @foreach($lines as $line)
    <tr><td>{{ $line['name'] }}@if($line['bulk_unit']) <span class="muted small">{{ $line['bulk_unit'] }} of {{ $line['units_per_bulk'] }}</span>@endif</td>
      <td class="right">{{ $qty($line['quantity']) }}</td><td class="right">{{ money($line['unit_price']) }}</td><td class="right">{{ money($line['line_total']) }}</td></tr>
  @endforeach
  </tbody>
  <tfoot>
    <tr><td><b>Total items</b></td><td class="right"><b data-figure="items">{{ $qty($lines->sum('quantity')) }}</b></td><td colspan="2"></td></tr>
  @if($sums)
    <tr><td colspan="3" class="right">Subtotal</td><td class="right">{{ money($sums['subtotal']) }}</td></tr>
    @if($sums['discount'])<tr><td colspan="3" class="right">Discount</td><td class="right">-{{ money($sums['discount']) }}</td></tr>@endif
    @if($sums['tax'])<tr><td colspan="3" class="right">{{ $sums['tax_name'] }} {{ (float) $sums['tax_rate'] }}%{{ $sums['tax_mode'] === 'inclusive' ? ' (included)' : '' }}</td><td class="right">{{ money($sums['tax']) }}</td></tr>@endif
    <tr><td colspan="3" class="right"><b>Total</b></td><td class="right"><b data-figure="total">{{ money($sums['total']) }}</b></td></tr>
    @if($invoice->sale)
      @if($invoice->sale->returned_total)<tr><td colspan="3" class="right">Less returns</td><td class="right">-{{ money($invoice->sale->returned_total) }}</td></tr>@endif
      @if($invoice->sale->moneyReceived())<tr><td colspan="3" class="right">Paid</td><td class="right">{{ money($invoice->sale->moneyReceived()) }}</td></tr>@endif
      <tr><td colspan="3" class="right"><b>Balance due</b></td><td class="right"><b data-figure="balance">{{ money($owed) }}</b></td></tr>
    @endif
  @endif
  </tfoot>
</table>
