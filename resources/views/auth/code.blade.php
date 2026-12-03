@extends('layouts.guest')
@section('title', 'Authorization code')
@section('heading', 'Enter your code')
@section('sub', 'We emailed you a 6-digit authorization code. It expires in '.config('wholesale.authorization_code_ttl_minutes').' minutes.')
@section('content')
<form method="POST" action="{{ route('login.code.verify') }}">@csrf
  <label for="code">6-digit code <span class="req">*</span></label>
  <input type="text" id="code" name="code" inputmode="numeric" maxlength="6" autocomplete="one-time-code" required autofocus>
  <div class="actions"><button class="btn primary" type="submit">Verify &amp; sign in</button></div>
</form>
<form method="POST" action="{{ route('login.code.resend') }}" style="margin-top:12px">@csrf<button class="btn sm" type="submit">Email me a new code</button></form>
@endsection
