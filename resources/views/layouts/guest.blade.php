<!doctype html>
<html lang="{{ config('wholesale.html_lang') }}">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>@yield('title', 'Sign in') · {{ config('wholesale.brand') }}</title>
  <link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ @filemtime(public_path('css/app.css')) }}">
</head>
<body class="lg">
<link rel="icon" type="image/png" href="{{ asset('images/logo-small.png') }}">
<main class="lg-card">
  <header class="lg-head">
    <img class="lg-logo" src="{{ asset('images/logo.png') }}" alt="" width="64" height="64">
    <div class="lg-name"><b>VALENCE</b><span>ENTERPRISES</span></div>
    <div class="lg-partner"><img src="{{ asset('images/coca-cola.png') }}" alt="Coca-Cola" height="46"><b>MDP</b></div>
  </header>
  <img class="lg-drinks" src="{{ asset('images/drinks.webp') }}" alt="" width="1085" height="345">
  <div class="lg-form">
    @hasSection('bare')@else
    <h1>@yield('heading')</h1>
    <p class="muted" style="margin-top:0">@yield('sub')</p>
    @endif
    @if(session('status'))<div class="banner success">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="banner error">@foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif
    @yield('content')
  </div>
</main>
<script src="{{ asset('js/password-toggle.js') }}"></script>
</body>
</html>
