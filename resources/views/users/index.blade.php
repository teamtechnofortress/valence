@extends('layouts.app')
@section('title', 'Team')
@section('content')
<div class="page-head"><h1>Team</h1>
  @can('team.create')<a class="btn primary" href="{{ route('users.create') }}">Add Team Member</a>@endcan</div>
<form class="card" method="GET" style="display:flex;gap:12px;align-items:end;flex-wrap:wrap">
  <div><label>Role</label><select name="role"><option value="">All roles</option>@foreach($roles as $r)<option value="{{ $r->id }}" @selected(request('role')==$r->id)>{{ $r->name }}</option>@endforeach</select></div>
  <div><label>Status</label><select name="status"><option value="">Any</option><option value="active" @selected(request('status')==='active')>Active</option><option value="inactive" @selected(request('status')==='inactive')>Inactive</option></select></div>
  <button class="btn">Filter</button></form>
<div class="card"><table>
  <thead><tr><th>Name</th><th>Role</th><th>Status</th><th>Presence</th><th>Username</th><th>Phone</th><th></th></tr></thead>
  <tbody>@foreach($users as $u)
    <tr><td><b>{{ $u->name }}</b><div class="muted small">{{ $u->email }}</div></td><td>{{ $u->role->name }}</td>
      <td><span class="badge {{ $u->isActive() ? 'ok' : 'off' }}">{{ ucfirst($u->status) }}</span></td>
      <td>{{ $u->isOnline() ? 'Online' : 'Offline' }}</td><td class="small">{{ $u->username }}</td><td>{{ $u->phone ?: '—' }}</td>
      <td class="right">@can('team.edit')<a class="btn sm" href="{{ route('users.edit',$u) }}">Edit</a>@endcan
        @if(!$u->isOwner() && $u->id !== auth()->id())@can('team.delete')<form method="POST" action="{{ route('users.destroy',$u) }}" style="display:inline" onsubmit="return confirm('Remove this team member?')">@csrf @method('DELETE')<button class="btn sm danger">Delete</button></form>@endcan @endif</td></tr>
  @endforeach</tbody></table></div>
@endsection
