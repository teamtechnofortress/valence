{{-- No prices: this is what goes on the vehicle. --}}
<table>
  <thead><tr><th>Item</th><th>Unit</th><th class="right">Quantity</th></tr></thead>
  <tbody>
  @foreach($invoice->sale->items as $item)
    <tr><td>{{ $item->name }}</td><td>{{ $item->bulk_unit ? $item->bulk_unit.' of '.$item->units_per_bulk : 'Single' }}</td><td class="right">{{ (float) $item->quantity }}</td></tr>
  @endforeach
  </tbody>
</table>
