@extends('layouts.app')
@section('title', 'Products')
@section('content')
<div class="page-head"><h1>Products</h1>
  <div class="head-actions">
    @can('stock_adjustments.create')<a class="btn" href="{{ route('stock.reconcile') }}">Reconcile Stock</a>@endcan
    @can('products.edit')<a class="btn" href="{{ route('damaged.create') }}">Damaged Stock</a>@endcan
    @can('products.create')<a class="btn primary" href="{{ route('products.create') }}">Add Product</a>@endcan
  </div></div>

<form class="card filters" method="GET">
  <div style="flex:1;min-width:220px"><label>Search</label>
    <input type="text" name="q" value="{{ request('q') }}" placeholder="Name, SKU or barcode"></div>
  <div><label>Status</label><select name="status">
    @foreach(['all'=>'All','active'=>'Active','inactive'=>'Inactive','low'=>'Low Stock','expiring'=>'Expiring Soon'] as $k=>$l)
      <option value="{{ $k }}" @selected($status===$k)>{{ $l }}</option>
    @endforeach</select></div>
  <div><label>Category</label><select name="category"><option value="">All</option>
    @foreach($categories as $c)<option value="{{ $c->id }}" @selected(request('category')==$c->id)>{{ $c->name }}</option>@endforeach
  </select></div>
  <button class="btn">Filter</button>
  @if(request()->hasAny(['q','status','category']))<a class="btn" href="{{ route('products.index') }}">Reset</a>@endif
</form>

<div class="card table-scroll">
  <table>
    <thead><tr><th></th><th>Product</th><th>SKU</th><th>Category</th><th>Stock</th><th>Cost</th><th>Selling Price</th><th></th></tr></thead>
    <tbody>
    @forelse($products as $p)
      <tr>
        <td>@if($p->image_url)<img class="thumb" src="{{ $p->image_url }}" alt="">@else<span class="thumb thumb-ph">▥</span>@endif</td>
        <td><b>{{ $p->name }}</b>
          @if($p->has_variants)<span class="badge plan">{{ $p->variants_count }} variants</span>@endif
          @if($p->status !== 'active')<span class="badge off">Inactive</span>@endif
          <div class="muted small">{{ $p->brand?->name }}{{ $p->barcode ? ' · '.$p->barcode : '' }}</div></td>
        <td class="small">{{ $p->sku }}</td>
        <td>{{ $p->category?->name ?? '—' }}</td>
        <td>{{ $p->displayStock() }} {{ $p->unit }}</td>
        <td>{{ money($p->cost) }}</td>
        <td>{{ money($p->selling_price) }}{{ $p->has_variants ? '+' : '' }}</td>
        <td class="right">
          @can('products.edit')<a class="btn sm" href="{{ route('products.edit',$p) }}">Edit</a>@endcan
          @can('products.delete')<form method="POST" action="{{ route('products.destroy',$p) }}" style="display:inline" onsubmit="return confirm('Remove this product?')">@csrf @method('DELETE')<button class="btn sm danger">Delete</button></form>@endcan
        </td>
      </tr>
    @empty
      <tr><td colspan="8" class="muted" style="text-align:center;padding:24px">
        No products found. @can('products.create')<a href="{{ route('products.create') }}">Add your first product</a>.@endcan</td></tr>
    @endforelse
    </tbody>
  </table>
  @if($products->hasPages())
  <div class="pager">
    <span class="muted small">{{ $products->firstItem() }}–{{ $products->lastItem() }} of {{ $products->total() }}</span>
    @if($products->previousPageUrl())<a class="btn sm" href="{{ $products->previousPageUrl() }}">Previous</a>@endif
    @if($products->nextPageUrl())<a class="btn sm" href="{{ $products->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
</div>
@endsection
