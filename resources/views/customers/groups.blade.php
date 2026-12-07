@extends('layouts.app')
@section('title', 'Customer Groups')
@section('content')
<div class="page-head"><h1>Customers</h1></div>
@include('customers._tabs', ['tab' => 'groups'])

@can('customers.create')
<div class="card" style="max-width:480px">
  <h3 class="form-section">Add Group</h3>
  <form method="POST" action="{{ route('customers.groups.store') }}">@csrf
    <label for="name">Name <span class="req">*</span></label><input type="text" id="name" name="name" value="{{ old('name') }}" maxlength="150" required>
    <div class="actions"><button class="btn primary">Add Group</button></div>
  </form>
</div>
@endcan

<div class="card"><table>
  <thead><tr><th>Name</th><th>Members</th><th class="right">Actions</th></tr></thead>
  <tbody>
  @forelse($groups as $group)
    <tr>
      <td>@can('customers.edit')<input type="text" name="name" value="{{ $group->name }}" form="group-{{ $group->id }}">@else<b>{{ $group->name }}</b>@endcan</td>
      <td><a href="{{ route('customers.index', ['tab' => 'all', 'group' => $group->id]) }}">{{ $group->customers_count }}</a></td>
      <td class="right">
        @can('customers.edit')<form id="group-{{ $group->id }}" method="POST" action="{{ route('customers.groups.update', $group) }}" style="display:inline">@csrf @method('PUT')<button class="btn sm">Save</button></form>@endcan
        @can('customers.delete')<form method="POST" action="{{ route('customers.groups.destroy', $group) }}" style="display:inline" onsubmit="return confirm('Delete this group?')">@csrf @method('DELETE')<button class="btn sm danger">Delete</button></form>@endcan
      </td>
    </tr>
  @empty
    <tr><td colspan="3" class="muted" style="text-align:center;padding:20px">No groups yet.</td></tr>
  @endforelse
  </tbody>
</table></div>
@endsection
