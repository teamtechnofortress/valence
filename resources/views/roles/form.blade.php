@extends('layouts.app')
@section('title', $role->exists ? ($readonly ? 'View Role' : 'Edit Role') : 'Create Role')
@section('content')
@php $checked = old('permissions', $granted); @endphp
<div class="page-head"><h1>{{ $role->exists ? ($readonly ? 'View Role' : 'Edit Role') : 'Create Role' }}</h1></div>
<form method="POST" action="{{ $role->exists ? route('roles.update',$role) : route('roles.store') }}">@csrf @if($role->exists && !$readonly) @method('PUT') @endif
  <div class="card">
    <div class="grid g2">
      <div><label for="name">Role Name <span class="req">*</span></label>
        <input type="text" id="name" name="name" value="{{ old('name',$role->name) }}" placeholder="e.g. Store Supervisor" @disabled($readonly || $role->is_system) required></div>
      <div><label for="description">Description</label><input type="text" id="description" name="description" value="{{ old('description',$role->description) }}" @disabled($readonly)></div>
    </div>
    @if($role->is_owner)<div class="banner info" style="margin-top:14px">Owner is a system role: every permission, always. It cannot be restricted.</div>@endif
    @if(!$readonly && $myPermissions !== null)<div class="banner info" style="margin-top:14px">You can only grant permissions you hold yourself; others are greyed out.</div>@endif
  </div>
  <div class="card" id="perm-grid">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px"><h2 style="margin:0">Permissions</h2>
      @unless($readonly)<label class="inline" style="margin:0"><input type="checkbox" data-select-all="#perm-grid"> <b>Select All</b></label>@endunless</div>
    <div class="perm-groups">
    @foreach(\Illuminate\Support\Arr::except($groups, ['brands', 'services']) as $gKey => $g)
      <div class="perm-group"><h3>{{ $g['label'] }} @unless($readonly)<label class="inline small" style="margin:0"><input type="checkbox" data-group-all> all</label>@endunless</h3>
        @foreach($g['permissions'] as $aKey => $aLabel)
          @php $key = "$gKey.$aKey"; $can = !$readonly && ($myPermissions === null || in_array($key, $myPermissions, true)); @endphp
          <label class="inline"><input type="checkbox" name="permissions[]" value="{{ $key }}" @checked(in_array($key,$checked) || $role->is_owner) @disabled(!$can)><span>{{ $aLabel }}</span></label>
        @endforeach</div>
    @endforeach</div>
  </div>
  <div class="actions">@unless($readonly)<button class="btn primary">Save</button>@endunless<a class="btn" href="{{ route('roles.index') }}">{{ $readonly ? 'Back' : 'Cancel' }}</a></div>
</form>
@endsection
