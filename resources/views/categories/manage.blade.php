@extends('layouts.app')
@section('title', 'Categories')
@section('content')
<div class="page-head"><h1>Categories</h1></div>

@can('categories.create')
<div class="card" style="max-width:560px">
  <h3 class="form-section">Add Category</h3>
  <form method="POST" action="{{ route('categories.store') }}">@csrf
    <div class="grid-2">
      <div><label for="name">Name <span class="req">*</span></label><input type="text" id="name" name="name" value="{{ old('name') }}" required></div>
      <div><label for="type">Type</label><select id="type" name="type">
        <option value="product" @selected(old('type')!=='service')>Product</option>
        <option value="service" @selected(old('type')==='service')>Service</option>
      </select></div>
    </div>
    <div class="actions"><button class="btn primary">Add Category</button></div>
  </form>
</div>
@endcan

<form class="card filters" method="GET">
  <div style="flex:1"><label>Search</label><input type="text" name="q" value="{{ request('q') }}" placeholder="Category name"></div>
  <button class="btn">Search</button>
  @if(request('q'))<a class="btn" href="{{ route('categories.manage') }}">Reset</a>@endif
</form>

<div class="card"><table>
  <thead><tr><th>Name</th><th>Type</th><th>Products</th><th>Services</th><th class="right">Actions</th></tr></thead>
  <tbody>
  @forelse($categories as $cat)
    <tr>
      <td>@can('categories.edit')<input type="text" name="name" value="{{ $cat->name }}" form="cat-{{ $cat->id }}">@else<b>{{ $cat->name }}</b>@endcan</td>
      <td>@can('categories.edit')<select name="type" form="cat-{{ $cat->id }}"><option value="product" @selected($cat->type==='product')>Product</option><option value="service" @selected($cat->type==='service')>Service</option></select>@else {{ ucfirst($cat->type) }} @endcan</td>
      <td>{{ $cat->products_count }}</td>
      <td>{{ $cat->services_count }}</td>
      <td class="right">
        @can('categories.edit')<form id="cat-{{ $cat->id }}" method="POST" action="{{ route('categories.update',$cat) }}" style="display:inline">@csrf @method('PUT')<button class="btn sm">Save</button></form>@endcan
        @can('categories.delete')<form method="POST" action="{{ route('categories.destroy',$cat) }}" style="display:inline" onsubmit="return confirm('Delete this category?')">@csrf @method('DELETE')<button class="btn sm danger">Delete</button></form>@endcan
      </td>
    </tr>
  @empty
    <tr><td colspan="5" class="muted" style="text-align:center;padding:20px">No categories yet.</td></tr>
  @endforelse
  </tbody>
</table></div>
@endsection
