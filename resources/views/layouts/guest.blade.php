<!doctype html>
<html lang="{{ config('wholesale.html_lang') }}">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>@yield('title', 'Sign in') · {{ config('wholesale.brand') }}</title>
  <link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ @filemtime(public_path('css/app.css')) }}">
</head>
<body>
<div class="guest">
  <section class="panel">
    <h1>Welcome back!</h1>
    <p style="font-size:17px;color:#e6e9f4">Manage your business with intelligence and ease.</p>
    <ul>
      <li>Unified dashboard for all your locations</li>
      <li>Instant sales &amp; inventory intelligence</li>
      <li>Seamless offline functionality</li>
      <li>Deep analytics</li>
      <li>Enterprise-grade security</li>
      <li>24/7 support</li>
    </ul>
    <p class="small" style="color:#9aa3bb">{{ config('wholesale.brand') }} · Built for Nigerian drinks wholesale · ₦ NGN</p>
  </section>
  <section class="form-side"><div class="form-box">
    <h1 style="margin-bottom:4px">@yield('heading')</h1>
    <p class="muted" style="margin-top:0">@yield('sub')</p>
    @if(session('status'))<div class="banner success">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="banner error">@foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif
    @yield('content')
  </div></section>
</div>
<script src="{{ asset('js/password-toggle.js') }}"></script>
</body>
</html>
