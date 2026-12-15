@extends('layouts.guest')
@section('heading', 'Sign in')
@section('sub', 'Sign in to your dashboard')
@section('bare', '1')
@section('content')
<form method="POST" action="{{ route('login.attempt') }}">@csrf
  <label for="identifier">Email / Username</label>
  <div class="lg-field"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/></svg><input type="text" id="identifier" name="identifier" value="{{ old('identifier') }}" placeholder="Enter your email or username" autocomplete="username" required autofocus></div>
  <label for="password">Password</label>
  <div class="lg-field"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg><input type="password" id="password" name="password" placeholder="Enter your password" autocomplete="current-password" required></div>
  <label class="inline"><input type="checkbox" name="remember" value="1"> Keep me signed in</label>
  <div style="margin:6px 0 14px"><a href="{{ route('password.request') }}">Recover password</a></div>
  <button class="btn primary" style="width:100%" type="submit">SIGN IN TO DASHBOARD</button>
</form>
@endsection
