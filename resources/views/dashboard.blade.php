@extends('layouts.app')
@section('title', 'Dashboard')
@section('content')
@php
  $money = $stats['money'] ?? null;
  $sales = $stats['sales'] ?? null;
  $debt = $stats['debt'] ?? null;
  $stock = $stats['stock'] ?? null;
  $customers = $stats['customers'] ?? null;
  $spent = $stats['spent'] ?? null;

  // "▲ 12% vs last month" — nothing to compare with when the earlier figure is zero.
  $change = function ($now, $before, string $against) {
      if ($before <= 0) {
          return null;
      }
      $pct = ($now - $before) * 100 / $before;

      return ($pct >= 0 ? '▲ ' : '▼ ').number_format(abs($pct), 0)."% vs {$against}";
  };
  $number = fn ($n) => rtrim(rtrim(number_format($n, 3, '.', ','), '0'), '.');
  $percent = fn ($now, $before, bool $goodWhenUp = true) => $before > 0 ? [($now - $before) * 100 / $before, $goodWhenUp] : null;
@endphp

<div class="dash">
<header class="dash-banner">
  <div><h1>{{ $business->name }}</h1>@if($tagline)<div class="dash-tagline">{{ $tagline }}</div>@endif</div>
  <div class="dash-who"><b>{{ $user->name }}</b><span>{{ $user->role->name }}</span></div>
</header>

<div class="page-head">
  <div class="muted">Welcome back, {{ $user->name }}! {{ fmt_date(now()) }}@if($stats && $stats['ownOnly'] && $money) · showing your own sales only @endif</div>
  <div class="head-actions">
    @can('sales.create')<a class="btn primary" href="{{ route('sales.create') }}">New Sale</a>@endcan
    @can('products.create')<a class="btn" href="{{ route('products.create') }}">Add Product</a>@endcan
  </div>
</div>

@if($stock && ! $stock['products'])
  <div class="banner info">No products yet. @can('products.create')<a href="{{ route('products.create') }}"><b>Add your first product →</b></a>@endcan</div>
@endif
@if($profileIncomplete)
  <div class="banner info">Complete your business profile — add your street, city and state.
    @can('settings.edit')<a href="{{ route('settings.show','business') }}"><b>Open Business Details →</b></a>@endcan</div>
@endif

@if($stats && $stats['day'])
<h2 class="day-head">Today · {{ fmt_date(now()) }}</h2>
<div class="day-grid">
  @foreach($stats['day'] as $card)
    @include('dashboard-parts.day-card', ['card' => $card])
  @endforeach
</div>
<h2 class="day-head">This month</h2>
@endif

@if($sales || $debt)
<div class="kpis">
  @if($sales)
    @include('dashboard-parts.kpi', ['icon' => 'money', 'label' => 'Total revenue · this month', 'figure' => 'revenue', 'value' => money($sales['month']['revenue']),
      'trend' => $percent($sales['month']['revenue'], $sales['last']['revenue']), 'note' => 'Includes sales still owing'])
    @include('dashboard-parts.kpi', ['icon' => 'box', 'label' => 'Cases sold · this month', 'figure' => 'cases', 'value' => $number($sales['month']['cases']),
      'trend' => $percent($sales['month']['cases'], $sales['last']['cases']), 'note' => 'Crates and packs, not single bottles'])
    @if($stats['can']['profit'])
      @include('dashboard-parts.kpi', ['icon' => 'up', 'label' => 'Gross profit · this month', 'figure' => 'profit', 'value' => money($sales['month']['profit']),
        'trend' => $percent($sales['month']['profit'], $sales['last']['profit']), 'note' => 'Sales less cost, before expenses'])
    @endif
  @endif
  @if($debt)
    @include('dashboard-parts.kpi', ['icon' => 'debt', 'label' => 'Total debtors · owed now', 'figure' => 'debt', 'value' => money($debt['total']),
      'trend' => $percent($debt['total'], $debt['before'], false), 'note' => $debt['count'].' '.Str::plural('debtor', $debt['count'])])
  @endif
</div>
@if($stats['can']['profit'] && $sales['uncosted'])
  <p class="help" style="margin:-8px 0 14px">Profit looks higher than it is: no cost price was set for {{ implode(', ', array_slice($sales['uncosted'], 0, 3)) }}@if(count($sales['uncosted']) > 3) and {{ count($sales['uncosted']) - 3 }} more @endif.</p>
@endif
@endif

{{-- The client's own figures, kept from before, and what was spent. --}}
@if($money || $spent)
<div class="strip card">
  @if($money)
  <div><span class="stat-label">Money received from customers · this month</span><b data-figure="received">{{ money($money['month']['received']) }}</b>
    <span class="small muted">Today {{ money($money['today']['received']) }}@if($c = $change($money['month']['received'], $money['last']['received'], 'last month')) · {{ $c }}@endif · All time {{ money($money['allTime']) }}@if($money['month']['out']) · after {{ money($money['month']['out']) }} given back @endif</span></div>
  <div><span class="stat-label">Returned value · this month</span><b data-figure="returned">{{ money($money['month']['returned']) }}</b>
    <span class="small muted">{{ $money['returnCount'] }} {{ Str::plural('return', $money['returnCount']) }}, {{ $money['refundCount'] }} refunded {{ Str::plural('sale', $money['refundCount']) }} · Today {{ money($money['today']['returned']) }}@can('returns.view') · <a href="{{ route('sales.returns') }}">See returns</a>@endcan</span></div>
  @endif
  @if($sales)
  <div><span class="stat-label">Discounts given · this month</span><b data-figure="discounts">{{ money($sales['month']['discount']) }}</b>
    <span class="small muted">Today {{ money($sales['today']['discount']) }}@if($c = $change($sales['month']['discount'], $sales['last']['discount'], 'last month')) · {{ $c }} @endif @can('reports.view') · <a href="{{ route('reports.show', 'discounts') }}">See discounts</a>@endcan</span></div>
  @endif
  @if($spent)
  <div><span class="stat-label">Total expenses · this month</span><b data-figure="expenses">{{ money($spent['month']) }}</b>
    <span class="small muted">Today {{ money($spent['today']) }}@if($c = $change($spent['month'], $spent['last'], 'last month')) · {{ $c }}@endif · All time {{ money($spent['allTime']) }}@can('expenses.view') · <a href="{{ route('expenses.index') }}">See expenses</a>@endcan</span></div>
  @endif
</div>
@endif

<div class="dash-row">
  @if($sales)
  <div class="card"><h2>Sales trend</h2><p class="sub">Daily sales over the last 30 days</p>
    @if(max($sales['trend']) > 0)
      @include('dashboard-parts.trend', ['trend' => $sales['trend']])
    @else
      <p class="muted">No sales in the last 30 days.</p>
    @endif
  </div>
  <div class="card"><h2>Top products</h2><p class="sub">Best selling products this month</p>
    @php $lead = max(0.01, (float) $sales['top']->max('share')); @endphp
    <ol class="top-list">
    @forelse($sales['top'] as $row)
      <li>
        <span class="rank">{{ $loop->iteration }}.</span>
        @if($row['image'])<img class="thumb" src="{{ $row['image'] }}" alt="">
        @else<span class="thumb thumb-ph" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor"><path d="M10 2h4v4l1.5 3c.4.7.5 1.4.5 2.200V20a2 2 0 0 1-2 2h-4a2 2 0 0 1-2-2v-8.800c0-.8.100-1.500.500-2.200L10 6z"/></svg></span>@endif
        <div><div class="bar-label"><span>{{ $row['name'] }}{{ $row['cases'] ? ' - '.$number($row['cases']).' cases' : '' }}</span><b>{{ number_format($row['share'], 0) }}%</b></div>
          <div class="bar"><i style="width:{{ round($row['share'] * 100 / $lead, 2) }}%"></i></div></div>
      </li>
    @empty <li class="muted">No sales yet this month.</li> @endforelse
    </ol>
  </div>
  @endif
  @if($debt)
  <div class="card"><h2>Debtors</h2><p class="sub">Customer debt aging overview</p>
    @if($debt['count'])
      <div class="table-scroll"><table class="tight"><thead><tr><th>Customer</th><th class="right">Amount owed</th><th class="right">Days overdue</th></tr></thead><tbody>
        @foreach($debt['list'] as $row)
          <tr><td>{{ $row['name'] }}@if($row['salesman']) <span class="badge off">Salesman</span>@endif</td>
            <td class="right">{{ money($row['amount']) }}</td>
            <td class="right">@if($row['days']){{ $row['days'] }} {{ Str::plural('day', $row['days']) }} <span class="pill bad">Overdue</span>@else<span class="pill ok">Not due</span>@endif</td></tr>
        @endforeach
      </tbody></table></div>
      @if($debt['count'] > $debt['list']->count())<p class="help">Showing {{ $debt['list']->count() }} of {{ $debt['count'] }}, longest overdue first.</p>@endif
      <p class="help">{{ $debt['overdue'] ? money($debt['overdue']).' is past its due date.' : 'Nothing is past its due date.' }}@can('credits.view') <a href="{{ route('credits.index') }}">All debts →</a>@endcan</p>
    @else <p class="muted">Nobody owes you anything.</p> @endif
  </div>
  @endif
</div>

<div class="dash-row">
  @if($stock && $stock['products'])
  <div class="stack">
    <div class="card"><h2>Inventory</h2><p class="sub">Current stock, highest first</p>
      <div class="table-scroll"><table class="tight inventory"><thead><tr><th>Product</th><th class="right">Stock</th><th class="right">Reorder level</th><th class="right">Status</th></tr></thead><tbody>
        @foreach($stock['list']->take(5) as $row)
          <tr><td>@can('products.edit')<a href="{{ route('products.edit', $row['id']) }}">{{ $row['name'] }}</a>@else{{ $row['name'] }}@endcan</td>
            <td class="right">{{ $row['stock'] }}</td><td class="right muted">{{ $row['level'] }}</td>
            <td class="right"><span class="pill {{ $row['state'][0] }}">{{ $row['state'][1] }}</span></td></tr>
        @endforeach
      </tbody></table></div>
      <p class="help"><a href="{{ route('products.index') }}">All products →</a></p>
    </div>
    @if($stock['low'])
    <div class="card low-alert">
      <span class="alert-dot" aria-hidden="true">!</span>
      <div><b>Low stock alert</b><div class="small">{{ $stock['low'] }} {{ Str::plural('product', $stock['low']) }} at or below the reorder level, for example {{ $stock['first']['name'] }} ({{ $stock['first']['stock'] }} left).</div></div>
      <a class="btn primary" href="{{ route('products.index', ['status' => 'low']) }}">Restock Now</a>
    </div>
    @endif
  </div>
  @endif
  @if($sales)
  <div class="card"><h2>Sales by category</h2><p class="sub">Distribution across product categories this month</p>
    @if($sales['categories']->isNotEmpty())
      @include('dashboard-parts.circle', ['rows' => $sales['categories']])
    @else <p class="muted">No sales yet this month.</p> @endif
  </div>
  <div class="card"><h2>Payment method</h2><p class="sub">Payment breakdown this month</p>
    @php
      $mix = $money['methods']->map(fn ($row) => ['label' => $row['label'], 'amount' => $row['amount']]);
      if ($sales['onCredit']) { $mix->push(['label' => 'Still on credit', 'amount' => $sales['onCredit']]); }
      if ($mix->count() > 6) { $mix = $mix->take(5)->push(['label' => 'Other', 'amount' => $mix->slice(5)->sum('amount')]); }
      $whole = max(1, $mix->sum('amount'));
      $mix = $mix->map(fn ($row) => $row + ['share' => $row['amount'] * 100 / $whole])->values();
    @endphp
    @if($mix->isNotEmpty())
      @include('dashboard-parts.circle', ['rows' => $mix, 'pie' => true])
    @else <p class="muted">No money received yet this month.</p> @endif
    <div class="pay-foot">
      <div><span>Total transactions this month</span><b>{{ number_format($sales['month']['count']) }}</b></div>
      <div><span>Cash collected</span><b>{{ money($money['methods']->firstWhere('label', 'Cash')['amount'] ?? 0) }}</b></div>
    </div>
  </div>
  @endif
</div>

@if($sales)
<div class="grid g4">
  <div class="card tile"><div class="stat-label">Sales today</div><div class="stat" data-figure="today">{{ money($sales['today']['revenue']) }}</div>
    <div class="small muted">{{ $change($sales['today']['revenue'], $sales['yesterday']['revenue'], 'yesterday') ?? $sales['today']['count'].' '.Str::plural('sale', $sales['today']['count']) }}</div></div>
  <div class="card tile"><div class="stat-label">Total transactions</div><div class="stat" data-figure="transactions">{{ number_format($sales['transactions']) }}</div>
    <div class="small muted">{{ $sales['owing'] }} still owing</div></div>
  @if($stock)
  <div class="card tile"><div class="stat-label">Products</div><div class="stat" data-figure="products">{{ number_format($stock['products']) }}</div>
    <div class="small muted">{{ $stock['low'] }} low on stock</div></div>
  @endif
  @if($customers)
  <div class="card tile"><div class="stat-label">Total salesmen</div><div class="stat" data-figure="customers">{{ number_format($customers['total']) }}</div>
    <div class="small muted">{{ $customers['month'] }} new this month</div></div>
  @endif
</div>
@endif

<div class="grid g2">
  <div class="card"><h2>Business summary</h2>
    <table><tbody>
      <tr><td class="muted">Business</td><td>{{ $business->name }} <span class="muted small">({{ $business->code }})</span></td></tr>
      <tr><td class="muted">Type</td><td>{{ $business->type }}</td></tr>
      <tr><td class="muted">Status</td><td><span class="badge ok">{{ $business->status }}</span></td></tr>
      <tr><td class="muted">Store</td><td>{{ $store?->name }}</td></tr>
      <tr><td class="muted">Team members</td><td>{{ $memberCount }}</td></tr>
      @if($sales)<tr><td class="muted">This month</td><td><b>{{ money($sales['month']['revenue']) }}</b></td></tr>@endif
    </tbody></table></div>
  <div class="card"><h2>Quick actions</h2>
    <div class="quick">
      @can('sales.create')<a class="btn" href="{{ route('sales.create') }}">New Sale</a>@endcan
      @can('products.create')<a class="btn" href="{{ route('products.create') }}">Add Product</a>@endcan
      @can('returns.create')<a class="btn" href="{{ route('sales.returns.create') }}">Record a Return</a>@endcan
      @can('sales.view')<a class="btn" href="{{ route('sales.index') }}">Sales History</a>@endcan
      @can('products.view')<a class="btn" href="{{ route('products.index') }}">Products</a>@endcan
    </div>
  </div>
</div>
</div>
@endsection
