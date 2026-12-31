<!doctype html>
<html lang="{{ config('wholesale.html_lang') }}">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>@yield('title', 'Dashboard') · {{ config('wholesale.brand') }}</title>
  <link rel="icon" type="image/png" href="{{ asset('images/logo-small.png') }}">
  <link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ @filemtime(public_path('css/app.css')) }}">
</head>
<body>
@php
  $me = auth()->user();
  $store = $me->store();
  $quick = [['New Sale','sales.create','sales.create'],['Add Product','products.index','products.create'],['Add Customer','customers.create','customers.create'],
            ['Create Invoice','invoices.create','invoices.create'],['Record Expense','expenses.create','expenses.create'],['Record Purchase','purchases.create','purchases.create']];
  $palette = [];
  foreach ($quick as [$l,$r,$p]) { if ($me->hasPermission($p)) $palette[] = ['label'=>$l,'url'=>route($r),'group'=>'Quick action']; }
  foreach (config('navigation') as $sec) foreach ($sec['items'] as $it) {
      if (!$it['permission'] || $me->hasPermission($it['permission'])) $palette[] = ['label'=>$it['label'],'url'=>route($it['route']),'group'=>$sec['section'] ?? 'Go to'];
  }
@endphp
<div class="shell">
  <aside class="sidebar" id="sidebar">
    <div class="brand"><img src="{{ asset('images/logo-small.png') }}" alt="" width="30" height="30"><span>{{ config('wholesale.brand') }}</span></div>
    <div class="store-switch"><label>STORE</label><b style="color:#fff">{{ $store?->name }}</b></div>
    <nav class="nav" aria-label="Main">
      @php
        // Only the longest matching entry is lit, so /sales/returns does not also light up /sales.
        $current = collect(config('navigation'))->flatMap(fn($s) => $s['items'])->map(fn($i) => ltrim($i['uri'], '/'))
          ->filter(fn($uri) => request()->is($uri.'*'))->sortByDesc(fn($uri) => strlen($uri))->first();
      @endphp
      @foreach(config('navigation') as $section)
        @php $visible = collect($section['items'])->filter(fn($i) => !$i['permission'] || $me->hasPermission($i['permission'])); @endphp
        @if($visible->isNotEmpty())
          @if($section['section'])<div class="nav-section">{{ $section['section'] }}</div>@endif
          @foreach($visible as $item)
            <a href="{{ route($item['route']) }}" class="{{ ltrim($item['uri'], '/') === $current ? 'active' : '' }}">
              <span class="ico">{{ $item['icon'] }}</span>{{ $item['label'] }}@if($item['route'] === 'sales.waiting' && ($waiting = \App\Models\SavedSale::count()))<b class="nav-count"> ({{ $waiting }})</b>@endif @if($item['route'] === 'escalations.index' && ($fresh = \App\Models\Escalation::waitingFor($me)))<b class="nav-count"> ({{ $fresh }} new)</b>@endif @if($item['phase'])<span class="soon">soon</span>@endif
            </a>
          @endforeach
        @endif
      @endforeach
    </nav>
    <div class="me"><b>{{ $me->name }} — {{ $me->role->name }}</b><span class="muted small">{{ $me->username }}</span>
      <form method="POST" action="{{ route('logout') }}">@csrf<button class="btn sm" type="submit">Sign out</button></form></div>
  </aside>
  <div class="main">
    <header class="topbar">
      <button class="icon-btn" data-toggle-sidebar aria-label="Toggle sidebar">☰</button>
      <button class="search-btn" data-open-palette type="button">🔍 <span>Search or jump to…</span> <span class="keys"><kbd>Ctrl</kbd>+<kbd>K</kbd></span></button>
      <span class="spacer"></span>
      <span class="muted top-store">{{ $store?->name }}</span>
      <div class="dropdown"><button class="icon-btn" type="button" aria-label="Notifications">🔔</button><div class="dropdown-menu muted small">No notifications.</div></div>
      <div class="dropdown"><button class="icon-btn" type="button">{{ strtoupper(substr($me->name,0,1)) }} ▾</button>
        <div class="dropdown-menu"><b>{{ $me->name }}</b><div class="muted small">{{ $me->role->name }}</div><hr>
          <a href="{{ route('account.edit') }}">My Account</a>
          <form method="POST" action="{{ route('logout') }}">@csrf<button class="btn sm" style="margin-top:8px">Sign out</button></form></div></div>
    </header>
    <main class="content">
      @include('partials.flash')
      @yield('content')
    </main>
  </div>
</div>
<div class="palette-bg" id="palette"><div class="palette"><input type="text" placeholder="Search pages and quick actions…" autocomplete="off"><ul></ul></div></div>
<script>window.PALETTE_ITEMS = @json($palette);</script>
<script src="{{ asset('js/app.js') }}?v={{ @filemtime(public_path('js/app.js')) }}"></script>
<script src="{{ asset('js/password-toggle.js') }}"></script>
<script src="{{ asset('js/dates.js') }}?v={{ @filemtime(public_path('js/dates.js')) }}"></script>
</body>
</html>
