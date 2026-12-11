@extends('layouts.app')
@section('title', 'Product Price Overview')
@section('content')
<div class="page-head"><h1>Product Price Overview</h1></div>

<form class="card filters" method="GET" action="{{ route('prices.index') }}">
  <div><label for="f-q">Product</label><input type="text" id="f-q" name="q" value="{{ $search }}" placeholder="Name or SKU"></div>
  <button class="btn">Search</button>
  @if($search !== '')<a class="btn" href="{{ route('prices.index') }}">Reset</a>@endif
</form>

<div class="card table-scroll">
  <table>
    <thead><tr><th>Product</th><th class="right">Previous cost</th><th class="right">Current cost</th><th class="right">Change</th><th class="right">Selling price</th><th>Last bought</th><th></th></tr></thead>
    <tbody>
    @forelse($rows as $row)
      <tr>
        <td><a href="{{ route('prices.show', $row['product']) }}"><b>{{ $row['name'] }}</b></a><div class="small muted">per {{ $row['product']->unit }}</div></td>
        <td class="right">{{ $row['previous'] === null ? '—' : money($row['previous']) }}@if($row['changed'])<div class="small muted">until {{ fmt_date($row['changed']) }}</div>@endif</td>
        <td class="right"><b>{{ money($row['current']) }}</b></td>
        <td class="right">@if($row['previous'] === null || $row['previous'] === $row['current'])—@else{{ $row['current'] > $row['previous'] ? '▲' : '▼' }} {{ money(abs($row['current'] - $row['previous'])) }}@endif</td>
        <td class="right">{{ money($row['selling']) }}</td>
        <td>@if($row['last']){{ fmt_date($row['last']->purchase->purchase_date->toDateString().' 12:00') }}<div class="small muted">{{ $row['last']->purchase->supplier->name }}</div>@else<span class="muted">—</span>@endif</td>
        <td class="right"><a class="btn sm" href="{{ route('prices.show', $row['product']) }}">History</a></td>
      </tr>
    @empty
      <tr><td colspan="7" class="muted" style="text-align:center;padding:24px">{{ $search !== '' ? 'No products match.' : 'No products yet.' }}</td></tr>
    @endforelse
    </tbody>
  </table>
</div>
@endsection
