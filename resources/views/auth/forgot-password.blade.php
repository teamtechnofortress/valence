@extends('layouts.guest')
@section('title', 'Recover password')
@section('heading', 'Recover password')
@section('sub', 'Enter your email and we will send you a reset link.')
@section('content')
<form method="POST" action="{{ route('password.email') }}">@csrf
  <label for="email">Email <span class="req">*</span></label>
  <input type="email" id="email" name="email" value="{{ old('email') }}" required autofocus>
  <div class="actions"><button class="btn primary" type="submit">Send reset link</button><a class="btn" href="{{ route('login') }}">Back to sign in</a></div>
</form>
@endsection
