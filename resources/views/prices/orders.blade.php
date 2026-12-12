@extends('layouts.app')
@section('title', 'Every Order')
@section('content')
<div class="page-head"><h1>Every Order</h1>
  <div class="head-actions"><a class="btn" href="{{ route('prices.index') }}">Back</a> <a class="btn" href="{{ route('prices.export') }}">Download Excel</a></div></div>
<p class="muted">One row for every product on every purchase, even when the price did not change. Nothing is ever replaced.</p>

<form class="card filters" method="GET" action="{{ route('prices.orders') }}">
  <div><label for="f-product">Product</label><select id="f-product" name="product"><option value="">All products</option>
    @foreach($products as $p)<option value="{{ $p->id }}" @selected($product === $p->id)>{{ $p->name }} ({{ $p->sku }})</option>@endforeach</select></div>
  <button class="btn">Filter</button>
  @if($product)<a class="btn" href="{{ route('prices.orders') }}">Reset</a>@endif
</form>

<div class="card table-scroll">
  <table>
    <thead><tr><th>Date</th><th>SKU</th><th>Product</th><th>Supplier</th><th class="right">Quantity</th><th class="right">Unit price paid</th><th class="right">Total paid</th><th>Note</th></tr></thead>
    <tbody>
    @forelse($orders as $order)
      @php $item = $order['item']; @endphp
      <tr><td>{{ fmt_date($order['date']->toDateString().' 12:00') }}</td>
        <td class="muted">{{ $item->product?->sku }}</td>
        <td>{{ $order['name'] }}</td>
        <td>{{ $item->purchase->supplier->name }}<div class="small"><a href="{{ route('purchases.show', $item->purchase) }}">{{ $item->purchase->number }}</a></div></td>
        <td class="right">{{ (float) $item->quantity }} {{ $item->unit }}</td>
        <td class="right">{{ money($item->unit_cost) }}</td>
        <td class="right">{{ money($item->line_total) }}</td>
        <td>{{ $order['note'] }}</td></tr>
    @empty
      <tr><td colspan="8" class="muted" style="text-align:center;padding:24px">No purchases yet.</td></tr>
    @endforelse
    </tbody>
  </table>
</div>
@endsection
