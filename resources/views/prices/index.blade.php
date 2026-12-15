@extends('layouts.app')
@section('title', 'Product Price Overview')
@section('content')
<div class="page-head"><h1>Product Price Overview</h1>
  <div class="head-actions"><a class="btn" href="{{ route('prices.orders') }}">Every Order</a> <a class="btn" href="{{ route('prices.export') }}">Download Excel</a></div></div>

<form class="card filters" method="GET" action="{{ route('prices.index') }}">
  <div><label for="f-q">Product</label><input type="text" id="f-q" name="q" value="{{ $search }}" placeholder="Name or SKU"></div>
  <button class="btn">Search</button>
  @if($search !== '')<a class="btn" href="{{ route('prices.index') }}">Reset</a>@endif
</form>

<div class="card table-scroll">
  <table>
    <thead><tr><th>SKU</th><th>Product</th><th>Category</th><th class="right">Previous price</th><th class="right">Latest price</th><th class="right">Change</th><th class="right">Change %</th><th>Latest price date</th><th>Last bought</th><th></th></tr></thead>
    <tbody>
    @forelse($rows as $row)
      @php $up = $row['previous'] !== null && $row['current'] > $row['previous']; $down = $row['previous'] !== null && $row['current'] < $row['previous']; @endphp
      <tr>
        <td class="muted">{{ $row['product']->sku }}</td>
        <td><a href="{{ route('prices.show', $row['product']) }}"><b>{{ $row['name'] }}</b></a><div class="small muted">per {{ $row['product']->unit }}</div></td>
        <td>{{ $row['product']->category?->name ?? '—' }}</td>
        <td class="right">{{ $row['previous'] === null ? '—' : money($row['previous']) }}</td>
        <td class="right"><b>{{ money($row['current']) }}</b></td>
        <td class="right">@if($up || $down){{ $up ? '▲' : '▼' }} {{ money(abs($row['current'] - $row['previous'])) }}@else—@endif</td>
        <td class="right">@if($row['percent'] !== null && ($up || $down)){{ $row['percent'] > 0 ? '+' : '' }}{{ $row['percent'] }}%@else—@endif</td>
        <td>{{ $row['since'] ? fmt_date($row['since']->toDateString().' 12:00') : '—' }}</td>
        <td>@if($row['last']){{ fmt_date($row['last']->purchase->purchase_date->toDateString().' 12:00') }}<div class="small muted">{{ $row['last']->purchase->supplier->name }}</div>@else<span class="muted">—</span>@endif</td>
        <td class="right"><a class="btn sm" href="{{ route('prices.show', $row['product']) }}">History</a></td>
      </tr>
    @empty
      <tr><td colspan="10" class="muted" style="text-align:center;padding:24px">{{ $search !== '' ? 'No products match.' : 'No products yet.' }}</td></tr>
    @endforelse
    </tbody>
  </table>
</div>
@if(auth()->user()->isOwner())
<form class="card" method="POST" action="{{ route('prices.clear') }}" onsubmit="return confirm('Clear the whole price history for good? Current prices stay. This cannot be undone.')">
  @csrf @method('DELETE')
  <h2>Clear price history</h2>
  <p class="muted small">Only the Owner can do this. It forgets every earlier price (the Previous price, Change and History entries). Today's cost and selling prices are not touched, and purchases that still exist keep showing under Every Order.</p>
  <button class="btn danger">Clear Price History</button>
</form>
@endif
@endsection
