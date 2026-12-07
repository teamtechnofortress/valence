@extends('layouts.app')
@section('title', 'Roles')
@section('content')
<div class="page-head"><h1>Roles</h1>@can('roles.create')<a class="btn primary" href="{{ route('roles.create') }}">New Role</a>@endcan</div>
<div class="grid g3">
@foreach($roles as $role)
  <div class="card" style="margin:0"><h2>{{ $role->name }} @if($role->is_system)<span class="badge off">SYSTEM</span>@endif</h2>
    <p class="muted small" style="min-height:40px">{{ $role->description }}</p>
    <p>{{ $role->is_owner ? 'All ' : '' }}<b>{{ $role->permissionCount() }}</b> {{ Str::plural('permission', $role->permissionCount()) }} ·
      @can('team.view')<a href="{{ route('users.index', ['role' => $role->id]) }}"><b>{{ $role->users_count }}</b> {{ Str::plural('member', $role->users_count) }}</a>@else<b>{{ $role->users_count }}</b> {{ Str::plural('member', $role->users_count) }}@endcan</p>
    <div class="actions" style="margin-top:8px">
      @can('roles.view')<a class="btn sm" href="{{ route('roles.show',$role) }}">View</a>@endcan
      @if(!$role->is_owner)@can('roles.edit')<a class="btn sm" href="{{ route('roles.edit',$role) }}">Edit</a>@endcan @endif
      @if(!$role->is_system)@can('roles.delete')<form method="POST" action="{{ route('roles.destroy',$role) }}" style="display:inline" onsubmit="return confirm('Delete this role?')">@csrf @method('DELETE')<button class="btn sm danger">Delete</button></form>@endcan @endif
    </div></div>
@endforeach</div>
@endsection
