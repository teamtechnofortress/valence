@extends('layouts.guest')
@section('heading', 'Sign in')
@section('sub', 'Sign in to your dashboard')
@section('content')
<form method="POST" action="{{ route('login.attempt') }}">@csrf
  @php $mode = old('mode', 'email'); @endphp
  <div class="toggle">
    <label><input type="radio" name="mode" value="email" @checked($mode==='email')><span>Email</span></label>
    <label><input type="radio" name="mode" value="username" @checked($mode==='username')><span>Username</span></label>
  </div>
  <label for="identifier">Email / Username <span class="req">*</span></label>
  <input type="text" id="identifier" name="identifier" value="{{ old('identifier') }}" placeholder="you@example.com or INK-XXXXXXXX_name" autocomplete="username" required autofocus>
  <label for="password">Password <span class="req">*</span></label>
  <input type="password" id="password" name="password" autocomplete="current-password" required>
  <label class="inline"><input type="checkbox" name="remember" value="1"> Keep me signed in</label>
  <div style="margin:6px 0 14px"><a href="{{ route('password.request') }}">Recover password</a></div>
  <button class="btn primary" style="width:100%" type="submit">Sign In to Dashboard</button>
</form>
@endsection
