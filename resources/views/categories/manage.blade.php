@extends('layouts.app')
@section('title', 'Categories')
@section('content')
<div class="page-head"><h1>Categories</h1></div>

@can('categories.create')
<div class="card" style="max-width:560px">
  <h3 class="form-section">Add Category</h3>
  <form method="POST" action="{{ route('categories.store') }}">@csrf
    <label for="name">Name <span class="req">*</span></label><input type="text" id="name" name="name" value="{{ old('name') }}" required>
    <input type="hidden" name="type" value="product">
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
  <thead><tr><th>Name</th><th>Products</th><th class="right">Actions</th></tr></thead>
  <tbody>
  @forelse($categories as $cat)
    <tr>
      <td>@can('categories.edit')<input type="text" name="name" value="{{ $cat->name }}" form="cat-{{ $cat->id }}">@else<b>{{ $cat->name }}</b>@endcan</td>
      <td>{{ $cat->products_count }}</td>
      <td class="right">
        @can('categories.edit')<form id="cat-{{ $cat->id }}" method="POST" action="{{ route('categories.update',$cat) }}" style="display:inline">@csrf @method('PUT')<input type="hidden" name="type" value="{{ $cat->type }}"><button class="btn sm">Save</button></form>@endcan
        @can('categories.delete')<form method="POST" action="{{ route('categories.destroy',$cat) }}" style="display:inline" onsubmit="return confirm('Delete this category?')">@csrf @method('DELETE')<button class="btn sm danger">Delete</button></form>@endcan
      </td>
    </tr>
  @empty
    <tr><td colspan="3" class="muted" style="text-align:center;padding:20px">No categories yet.</td></tr>
  @endforelse
  </tbody>
</table></div>
@endsection
