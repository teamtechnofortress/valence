@extends('layouts.app')
@section('title', 'Services')
@section('content')
<div class="page-head"><h1>Services</h1>
  @can('services.create')<a class="btn primary" href="{{ route('services.create') }}">Add Service</a>@endcan</div>

<form class="card filters" method="GET">
  <div style="flex:1;min-width:200px"><label>Search</label><input type="text" name="q" value="{{ request('q') }}" placeholder="Name or description"></div>
  <div><label>Status</label><select name="status">
    <option value="">Any</option>
    <option value="active" @selected(request('status')==='active')>Active</option>
    <option value="inactive" @selected(request('status')==='inactive')>Inactive</option>
  </select></div>
  <div><label>Category</label><select name="category"><option value="">All</option>
    @foreach($categories as $c)<option value="{{ $c->id }}" @selected(request('category')==$c->id)>{{ $c->name }}</option>@endforeach
  </select></div>
  <button class="btn">Filter</button>
</form>

<div class="card"><table>
  <thead><tr><th>Service</th><th>Category</th><th>Price</th><th>Status</th><th></th></tr></thead>
  <tbody>
  @forelse($services as $s)
    <tr>
      <td><b>{{ $s->name }}</b>@if($s->description)<div class="muted small">{{ \Illuminate\Support\Str::limit($s->description, 80) }}</div>@endif</td>
      <td>{{ $s->category?->name ?? '—' }}</td>
      <td>{{ money($s->price) }}</td>
      <td><span class="badge {{ $s->status==='active' ? 'ok' : 'off' }}">{{ ucfirst($s->status) }}</span></td>
      <td class="right">
        @can('services.edit')<a class="btn sm" href="{{ route('services.edit',$s) }}">Edit</a>@endcan
        @can('services.delete')<form method="POST" action="{{ route('services.destroy',$s) }}" style="display:inline" onsubmit="return confirm('Remove this service?')">@csrf @method('DELETE')<button class="btn sm danger">Delete</button></form>@endcan
      </td>
    </tr>
  @empty
    <tr><td colspan="5" class="muted" style="text-align:center;padding:20px">No services yet. Services are sellable at the till and never affect stock.</td></tr>
  @endforelse
  </tbody>
</table></div>
@endsection
