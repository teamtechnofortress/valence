@extends('layouts.app')
@section('title', $member->exists ? 'Edit Team Member' : 'Add Team Member')
@section('content')
@php $ownerRow = $member->exists && $member->isOwner(); @endphp
<div class="page-head"><h1>{{ $member->exists ? 'Edit Team Member' : 'Add Team Member' }}</h1></div>
<div class="card" style="max-width:640px">
<form method="POST" action="{{ $member->exists ? route('users.update',$member) : route('users.store') }}">@csrf @if($member->exists) @method('PUT') @endif
  <label for="name">Name <span class="req">*</span></label><input type="text" id="name" name="name" value="{{ old('name',$member->name) }}" required>
  <label for="email">Email <span class="req">*</span></label><input type="email" id="email" name="email" value="{{ old('email',$member->email) }}" required>
  <label for="phone">Phone</label><input type="text" id="phone" name="phone" value="{{ old('phone',$member->phone) }}" placeholder="0803 123 4567">
  @if($member->exists)<div class="help">Username: <b>{{ $member->username }}</b></div>@else<div class="help">A username in the form BusinessCode_name is generated automatically.</div>@endif
  <label for="role_id">Role <span class="req">*</span></label>
  @if($ownerRow)<input type="text" value="Owner" disabled><div class="help">The owner's role is locked.</div>
  @else<select id="role_id" name="role_id" required><option value="">— Select role —</option>@foreach($roles as $r)<option value="{{ $r->id }}" @selected(old('role_id',$member->role_id)==$r->id)>{{ $r->name }}</option>@endforeach</select>
  <div class="help">You can only assign roles that grant no more than your own permissions.</div>@endif
  <label for="password">Password @if(!$member->exists)<span class="req">*</span>@endif</label>
  <input type="password" id="password" name="password" autocomplete="new-password" @required(!$member->exists)>
  <div class="help">Minimum {{ config('wholesale.min_password_length') }} characters.@if($member->exists) Leave blank to keep the current password.@endif</div>
  <label for="status">Status</label>
  @if($ownerRow)<input type="hidden" name="status" value="active"><input type="text" value="Active" disabled>@else
  <select id="status" name="status"><option value="active" @selected(old('status',$member->status)==='active')>Active</option><option value="inactive" @selected(old('status',$member->status)==='inactive')>Inactive</option></select>@endif
  <div class="actions"><button class="btn primary">Save</button><a class="btn" href="{{ route('users.index') }}">Cancel</a></div>
</form></div>
@endsection
