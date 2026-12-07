@extends('layouts.app')
@section('title', 'Team')
@section('content')
@php $keep = array_filter(request()->only('role', 'status'), 'is_string'); @endphp
<div class="page-head"><h1>Team</h1>
  <div class="actions">
    <a class="btn {{ $view === 'list' ? 'primary' : '' }}" href="{{ route('users.index', $keep + ['view' => 'list']) }}">List</a>
    <a class="btn {{ $view === 'grid' ? 'primary' : '' }}" href="{{ route('users.index', $keep + ['view' => 'grid']) }}">Grid</a>
    @can('team.create')<a class="btn primary" href="{{ route('users.create') }}">Add Team Member</a>@endcan
  </div></div>

<form class="card filters" method="GET" action="{{ route('users.index') }}">
  <input type="hidden" name="view" value="{{ $view }}">
  <div><label for="f-role">Role</label><select id="f-role" name="role"><option value="">All roles</option>@foreach($roles as $r)<option value="{{ $r->id }}" @selected(request('role')==$r->id)>{{ $r->name }}</option>@endforeach</select></div>
  <div><label for="f-status">Status</label><select id="f-status" name="status"><option value="">Any</option><option value="active" @selected(request('status')==='active')>Active</option><option value="inactive" @selected(request('status')==='inactive')>Inactive</option></select></div>
  <button class="btn">Filter</button>
  <a class="btn" href="{{ route('users.index', ['view' => $view]) }}">Reset</a>
</form>

@if($users->isEmpty())
  <div class="card muted">No team members match.</div>
@elseif($view === 'grid')
<div class="grid g3">
  @foreach($users as $u)
    <div class="card" style="margin:0" data-member="{{ $u->id }}">
      <h2>{{ $u->name }}</h2>
      <p><b>{{ $u->role->name }}</b> · <span class="badge {{ $u->isActive() ? 'ok' : 'off' }}">{{ ucfirst($u->status) }}</span>
        <span class="badge {{ $u->isActive() && $u->isOnline() ? 'ok' : 'off' }}">{{ $u->isActive() && $u->isOnline() ? 'Online' : 'Offline' }}</span></p>
      <p class="small muted" style="word-break:break-all">{{ $u->username }}<br>{{ $u->email }}<br>{{ $u->phone ?: 'No phone' }}</p>
      <div class="actions" style="margin-top:8px">@include('users._actions')</div>
    </div>
  @endforeach
</div>
@else
<div class="card table-scroll"><table>
  <thead><tr><th>Name</th><th>Role</th><th>Status</th><th>Presence</th><th>Username</th><th>Phone</th><th></th></tr></thead>
  <tbody>@foreach($users as $u)
    <tr data-member="{{ $u->id }}"><td><b>{{ $u->name }}</b><div class="muted small">{{ $u->email }}</div></td><td>{{ $u->role->name }}</td>
      <td><span class="badge {{ $u->isActive() ? 'ok' : 'off' }}">{{ ucfirst($u->status) }}</span></td>
      <td>{{ $u->isActive() && $u->isOnline() ? 'Online' : 'Offline' }}</td><td class="small">{{ $u->username }}</td><td>{{ $u->phone ?: '—' }}</td>
      <td class="right" style="white-space:nowrap">@include('users._actions')</td></tr>
  @endforeach</tbody></table></div>
@endif

<div class="card table-scroll" style="margin-top:16px"><h2>Drivers</h2><p class="muted small">Drivers take deliveries out. They do not sign in.</p>
  <table><thead><tr><th>Name</th><th>Phone</th><th>Vehicle</th><th>Status</th></tr></thead><tbody>
  @forelse($drivers as $driver)
    <tr><td><b>{{ $driver->name }}</b></td><td>{{ $driver->phone ?: '—' }}</td><td>{{ $driver->vehicle ?: '—' }}</td><td><span class="badge {{ $driver->is_active ? 'ok' : 'off' }}">{{ $driver->is_active ? 'Active' : 'Inactive' }}</span></td></tr>
  @empty
    <tr><td colspan="4" class="muted">No drivers yet.</td></tr>
  @endforelse
  </tbody></table>
  @can('settings.view')<p class="help"><a href="{{ route('settings.show', 'drivers') }}">Manage drivers →</a></p>@endcan
</div>
@endsection
