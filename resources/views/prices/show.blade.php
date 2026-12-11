@extends('layouts.app')
@section('title', 'Price history: '.$product->name)
@section('content')
<div class="page-head"><h1>{{ $product->name }}</h1><div class="head-actions"><a class="btn" href="{{ route('prices.index') }}">Back</a></div></div>

<div class="card table-scroll">
  <h2>Price changes</h2>
  <table>
    <thead><tr><th>Changed</th>@if($product->has_variants)<th>Variant</th>@endif<th class="right">Cost before</th><th class="right">Cost after</th><th class="right">Selling before</th><th class="right">Selling after</th><th>By</th></tr></thead>
    <tbody>
    @forelse($changes as $change)
      <tr><td>{{ fmt_datetime($change->created_at) }}</td>@if($product->has_variants)<td>{{ $variants->get($change->product_variant_id)?->label() }}</td>@endif
        <td class="right">{{ money($change->old_cost) }}</td><td class="right">{{ money($change->new_cost) }}</td>
        <td class="right">{{ money($change->old_price) }}</td><td class="right">{{ money($change->new_price) }}</td>
        <td>{{ $change->user?->name ?? '—' }}</td></tr>
    @empty
      <tr><td colspan="7" class="muted" style="text-align:center;padding:20px">The price has not changed.</td></tr>
    @endforelse
    </tbody>
  </table>
</div>

<div class="card table-scroll">
  <h2>What suppliers charged</h2>
  <table>
    <thead><tr><th>Date</th><th>Supplier</th><th>Purchase</th>@if($product->has_variants)<th>Variant</th>@endif<th class="right">Quantity</th><th class="right">Cost each</th><th class="right">Excise each</th></tr></thead>
    <tbody>
    @forelse($purchases as $item)
      <tr><td>{{ fmt_date($item->purchase->purchase_date->toDateString().' 12:00') }}</td>
        <td>{{ $item->purchase->supplier->name }}</td>
        <td>@can('purchases.view')<a href="{{ route('purchases.show', $item->purchase) }}">{{ $item->purchase->number }}</a>@endcan</td>
        @if($product->has_variants)<td>{{ $variants->get($item->product_variant_id)?->label() }}</td>@endif
        <td class="right">{{ (float) $item->quantity }} {{ $item->unit }}</td>
        <td class="right">{{ money($item->unit_cost) }}</td>
        <td class="right">{{ money($item->excise_each) }}</td></tr>
    @empty
      <tr><td colspan="7" class="muted" style="text-align:center;padding:20px">Not bought from a supplier yet.</td></tr>
    @endforelse
    </tbody>
  </table>
</div>
@endsection
