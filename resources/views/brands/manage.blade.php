@extends('layouts.app')
@section('title', 'Brands')
@section('content')
<div class="page-head"><h1>Brands</h1></div>

@can('brands.create')
<div class="card" style="max-width:480px">
  <h3 class="form-section">Add Brand</h3>
  <form method="POST" action="{{ route('brands.store') }}">@csrf
    <label for="name">Name <span class="req">*</span></label><input type="text" id="name" name="name" value="{{ old('name') }}" required>
    <div class="actions"><button class="btn primary">Add Brand</button></div>
  </form>
</div>
@endcan

<form class="card filters" method="GET">
  <div style="flex:1"><label>Search</label><input type="text" name="q" value="{{ request('q') }}" placeholder="Brand name"></div>
  <button class="btn">Search</button>
  @if(request('q'))<a class="btn" href="{{ route('brands.manage') }}">Reset</a>@endif
</form>

<div class="card"><table>
  <thead><tr><th>Name</th><th>Products</th><th class="right">Actions</th></tr></thead>
  <tbody>
  @forelse($brands as $brand)
    <tr>
      <td>@can('brands.edit')<input type="text" name="name" value="{{ $brand->name }}" form="brand-{{ $brand->id }}">@else<b>{{ $brand->name }}</b>@endcan</td>
      <td>{{ $brand->products_count }}</td>
      <td class="right">
        @can('brands.edit')<form id="brand-{{ $brand->id }}" method="POST" action="{{ route('brands.update',$brand) }}" style="display:inline">@csrf @method('PUT')<button class="btn sm">Save</button></form>@endcan
        @can('brands.delete')<form method="POST" action="{{ route('brands.destroy',$brand) }}" style="display:inline" onsubmit="return confirm('Delete this brand?')">@csrf @method('DELETE')<button class="btn sm danger">Delete</button></form>@endcan
      </td>
    </tr>
  @empty
    <tr><td colspan="3" class="muted" style="text-align:center;padding:20px">No brands yet.</td></tr>
  @endforelse
  </tbody>
</table></div>
@endsection
