@extends('layouts.guest')
@section('title', 'Reset password')
@section('heading', 'Choose a new password')
@section('content')
<form method="POST" action="{{ route('password.update') }}">@csrf
  <input type="hidden" name="token" value="{{ $token }}">
  <label for="email">Email <span class="req">*</span></label>
  <input type="email" id="email" name="email" value="{{ old('email', $email) }}" required>
  <label for="password">New password <span class="req">*</span></label>
  <input type="password" id="password" name="password" autocomplete="new-password" required>
  <div class="help">At least {{ config('wholesale.min_password_length') }} characters.</div>
  <label for="password_confirmation">Confirm password <span class="req">*</span></label>
  <input type="password" id="password_confirmation" name="password_confirmation" autocomplete="new-password" required>
  <div class="actions"><button class="btn primary" type="submit">Reset password</button></div>
</form>
@endsection
