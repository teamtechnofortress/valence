@extends('layouts.app')
@section('title', 'My Account')
@section('content')
<div class="page-head"><h1>My Account</h1></div>
<div class="grid g2">
  <div class="card"><h2>Account information</h2>
    <table><tbody>
      <tr><td class="muted">Username</td><td>{{ $user->username }}</td></tr>
      <tr><td class="muted">Email</td><td>{{ $user->email }}</td></tr>
      <tr><td class="muted">Phone</td><td>{{ $user->phone ?: '—' }}</td></tr>
      <tr><td class="muted">Role</td><td>{{ $user->role->name }}</td></tr>
      <tr><td class="muted">Business</td><td>{{ $user->business->name }} ({{ $user->business->code }})</td></tr>
    </tbody></table>
    <h2 style="margin-top:22px">Update profile</h2>
    <form method="POST" action="{{ route('account.profile') }}">@csrf @method('PUT')
      <label for="name">Name <span class="req">*</span></label><input type="text" id="name" name="name" value="{{ old('name', $user->name) }}" required>
      <label for="phone">Phone</label><input type="text" id="phone" name="phone" value="{{ old('phone', $user->phone) }}" placeholder="0803 123 4567">
      <label for="date_of_birth">Date of birth</label><input type="date" id="date_of_birth" name="date_of_birth" value="{{ old('date_of_birth', $user->date_of_birth?->format('Y-m-d')) }}">
      <label for="gender">Gender</label>
      <select id="gender" name="gender"><option value="">—</option>@foreach(['male','female','other'] as $g)<option value="{{ $g }}" @selected(old('gender',$user->gender)===$g)>{{ ucfirst($g) }}</option>@endforeach</select>
      <div class="actions"><button class="btn primary">Update Profile</button></div>
    </form></div>
  <div class="card" id="security"><h2>Change password</h2>
    <form method="POST" action="{{ route('account.password') }}">@csrf @method('PUT')
      <label for="current_password">Current password <span class="req">*</span></label><input type="password" id="current_password" name="current_password" required>
      <label for="password">New password <span class="req">*</span></label><input type="password" id="password" name="password" required>
      <div class="help">Minimum {{ config('wholesale.min_password_length') }} characters.</div>
      <label for="password_confirmation">Confirm new password <span class="req">*</span></label><input type="password" id="password_confirmation" name="password_confirmation" required>
      <div class="actions"><button class="btn primary">Change Password</button></div>
    </form></div>
</div>
@endsection
