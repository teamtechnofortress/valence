@extends('layouts.app')
@section('title', 'Dashboard')
@section('content')
@php
  $money = $stats['money'] ?? null;
  $sales = $stats['sales'] ?? null;
  $debt = $stats['debt'] ?? null;
  $stock = $stats['stock'] ?? null;
  $customers = $stats['customers'] ?? null;

  // "▲ 12% vs last month" — nothing to compare with when the earlier figure is zero.
  $change = function ($now, $before, string $against) {
      if ($before <= 0) {
          return null;
      }
      $pct = ($now - $before) * 100 / $before;

      return ($pct >= 0 ? '▲ ' : '▼ ').number_format(abs($pct), 0)."% vs {$against}";
  };
  $number = fn ($n) => rtrim(rtrim(number_format($n, 3, '.', ','), '0'), '.');
@endphp

<div class="page-head">
  <div><h1>Welcome back, {{ $user->name }}!</h1>
    <div class="muted">{{ $store?->name }} · {{ fmt_date(now()) }}@if($stats && $stats['ownOnly'] && $money) · showing your own sales only @endif</div></div>
  <div class="head-actions">
    @can('sales.create')<a class="btn primary" href="{{ route('sales.create') }}">New Sale</a>@endcan
    @can('products.create')<a class="btn" href="{{ route('products.create') }}">Add Product</a>@endcan
  </div>
</div>

{{-- The client's three figures, first on the screen. --}}
@if($money || $debt)
<div class="grid g3 headline">
  @if($money)
  <div class="card hero">
    <div class="stat-label">Money received from customers · this month</div>
    <div class="hero-figure" data-figure="received">{{ money($money['month']['received']) }}</div>
    <div class="small">Today {{ money($money['today']['received']) }}@if($c = $change($money['month']['received'], $money['last']['received'], 'last month')) · {{ $c }}@endif</div>
    <div class="small muted">All time {{ money($money['allTime']) }}</div>
    @if($money['month']['out'])<div class="small muted">After {{ money($money['month']['out']) }} given back this month</div>@endif
  </div>
  @endif
  @if($debt)
  <div class="card hero">
    <div class="stat-label">Debt · owed to you now</div>
    <div class="hero-figure" data-figure="debt">{{ money($debt['total']) }}</div>
    <div class="small">{{ $debt['count'] }} {{ Str::plural('debtor', $debt['count']) }}</div>
    <div class="small muted">{{ $debt['overdue'] ? money($debt['overdue']).' is past its due date' : 'Nothing is past its due date' }}</div>
  </div>
  @endif
  @if($money)
  <div class="card hero">
    <div class="stat-label">Returned value · this month</div>
    <div class="hero-figure" data-figure="returned">{{ money($money['month']['returned']) }}</div>
    <div class="small">{{ $money['returnCount'] }} {{ Str::plural('return', $money['returnCount']) }}, {{ $money['refundCount'] }} refunded {{ Str::plural('sale', $money['refundCount']) }}</div>
    <div class="small muted">Today {{ money($money['today']['returned']) }}@can('returns.view') · <a href="{{ route('sales.returns') }}">See returns</a>@endcan</div>
  </div>
  @endif
</div>
@endif

@if($stock && $stock['low'])
  <div class="banner upgrade"><b>Low stock:</b> {{ $stock['low'] }} {{ Str::plural('product', $stock['low']) }} at or below the reorder level, for example {{ $stock['first']['name'] }} ({{ $stock['first']['stock'] }} left).
    <a href="{{ route('products.index', ['status' => 'low']) }}"><b>See low stock →</b></a></div>
@endif
@if($stock && ! $stock['products'])
  <div class="banner info">No products yet. @can('products.create')<a href="{{ route('products.create') }}"><b>Add your first product →</b></a>@endcan</div>
@endif
@if($profileIncomplete)
  <div class="banner info">Complete your business profile — add your street, city and state.
    @can('settings.edit')<a href="{{ route('settings.show','business') }}"><b>Open Business Details →</b></a>@endcan</div>
@endif

@if($sales)
<div class="grid g4">
  <div class="card tile"><div class="stat-label">Sales today</div><div class="stat" data-figure="today">{{ money($sales['today']['revenue']) }}</div>
    <div class="small muted">{{ $change($sales['today']['revenue'], $sales['yesterday']['revenue'], 'yesterday') ?? $sales['today']['count'].' '.Str::plural('sale', $sales['today']['count']) }}</div></div>
  <div class="card tile"><div class="stat-label">Sales this month</div><div class="stat" data-figure="revenue">{{ money($sales['month']['revenue']) }}</div>
    <div class="small muted">{{ $change($sales['month']['revenue'], $sales['last']['revenue'], 'last month') ?? 'Includes sales still owing' }}</div></div>
  <div class="card tile"><div class="stat-label">Crates & packs sold · month</div><div class="stat" data-figure="cases">{{ $number($sales['month']['cases']) }}</div>
    <div class="small muted">{{ $change($sales['month']['cases'], $sales['last']['cases'], 'last month') ?? 'Single bottles not counted' }}</div></div>
  @if($stats['can']['profit'])
  <div class="card tile"><div class="stat-label">Gross profit · month</div><div class="stat" data-figure="profit">{{ money($sales['month']['profit']) }}</div>
    <div class="small muted">{{ $change($sales['month']['profit'], $sales['last']['profit'], 'last month') ?? 'Sales less cost, before expenses' }}</div></div>
  @endif
  <div class="card tile"><div class="stat-label">Total transactions</div><div class="stat" data-figure="transactions">{{ number_format($sales['transactions']) }}</div>
    <div class="small muted">{{ $sales['owing'] }} still owing</div></div>
  @if($stock)
  <div class="card tile"><div class="stat-label">Products</div><div class="stat" data-figure="products">{{ number_format($stock['products']) }}</div>
    <div class="small muted">{{ $stock['low'] }} low on stock</div></div>
  @endif
  @if($customers)
  <div class="card tile"><div class="stat-label">Total customers</div><div class="stat" data-figure="customers">{{ number_format($customers['total']) }}</div>
    <div class="small muted">{{ $customers['month'] }} new this month</div></div>
  @endif
</div>

@if($stats['can']['profit'] && $sales['uncosted'])
  <p class="help" style="margin:-6px 0 16px">Profit looks higher than it is: no cost price was set for {{ implode(', ', array_slice($sales['uncosted'], 0, 3)) }}@if(count($sales['uncosted']) > 3) and {{ count($sales['uncosted']) - 3 }} more @endif.</p>
@endif

<div class="card">
  <h2>Sales trend <span class="muted small">last 30 days</span></h2>
  @php $peak = max($sales['trend']); @endphp
  @if($peak > 0)
    <div class="small muted">Best day {{ money($peak) }}</div>
    <div class="trend" role="img" aria-label="Daily sales for the last 30 days. Best day {{ money($peak) }}.">
      @foreach($sales['trend'] as $day => $amount)
        <div class="col {{ $loop->index < 5 ? 'start' : ($loop->remaining < 5 ? 'end' : '') }}" tabindex="0" data-tip="{{ fmt_date($day.' 12:00') }}: {{ money($amount) }}">
          <i style="height:{{ $amount > 0 ? max(2, round($amount * 100 / $peak, 2)) : 0 }}%"></i>
        </div>
      @endforeach
    </div>
    <div class="trend-axis small muted"><span>{{ fmt_date(array_key_first($sales['trend']).' 12:00') }}</span><span>{{ fmt_date(array_key_last($sales['trend']).' 12:00') }}</span></div>
    <details class="small"><summary>Show as a table</summary>
      <table class="mini"><thead><tr><th>Day</th><th class="right">Sales</th></tr></thead><tbody>
        @foreach(array_reverse(array_filter($sales['trend']), true) as $day => $amount)
          <tr><td>{{ fmt_date($day.' 12:00') }}</td><td class="right">{{ money($amount) }}</td></tr>
        @endforeach
      </tbody></table></details>
  @else
    <p class="muted">No sales in the last 30 days.</p>
  @endif
</div>

<div class="grid g3 charts">
  <div class="card"><h2>Top products <span class="muted small">this month</span></h2>
    @forelse($sales['top'] as $row)
      <div class="bar-row"><div class="bar-label"><span>{{ $row['name'] }}</span><span class="muted">{{ $row['cases'] ? $number($row['cases']).' cases · ' : '' }}{{ number_format($row['share'], 0) }}%</span></div>
        <div class="bar"><i style="width:{{ round($row['share'], 2) }}%"></i></div></div>
    @empty <p class="muted">No sales yet this month.</p> @endforelse
  </div>
  <div class="card"><h2>Sales by category <span class="muted small">this month</span></h2>
    @forelse($sales['categories'] as $row)
      <div class="bar-row"><div class="bar-label"><span>{{ $row['label'] }}</span><span class="muted">{{ number_format($row['share'], 0) }}%</span></div>
        <div class="bar"><i style="width:{{ round($row['share'], 2) }}%"></i></div></div>
    @empty <p class="muted">No sales yet this month.</p> @endforelse
  </div>
  <div class="card"><h2>How customers paid <span class="muted small">this month</span></h2>
    @forelse($money['methods'] as $row)
      <div class="bar-row"><div class="bar-label"><span>{{ $row['label'] }}</span><span class="muted">{{ money($row['amount']) }} · {{ number_format($row['share'], 0) }}%</span></div>
        <div class="bar"><i style="width:{{ round($row['share'], 2) }}%"></i></div></div>
    @empty <p class="muted">No money received yet this month.</p> @endforelse
    <p class="help">{{ $sales['month']['count'] }} {{ Str::plural('sale', $sales['month']['count']) }} · {{ money($money['month']['in']) }} came in</p>
  </div>
</div>
@endif

<div class="grid g2">
  @if($debt)
  <div class="card"><h2>Debtors</h2>
    @if($debt['count'])
      <div class="table-scroll"><table><thead><tr><th>Name</th><th class="right">Owes</th><th class="right">Overdue</th></tr></thead><tbody>
        @foreach($debt['list'] as $row)
          <tr><td>{{ $row['name'] }}@if($row['salesman']) <span class="badge off">Salesman</span>@endif</td>
            <td class="right">{{ money($row['amount']) }}</td>
            <td class="right">@if($row['days'])<span class="badge bad">{{ $row['days'] }} {{ Str::plural('day', $row['days']) }}</span>@else<span class="muted">Not yet</span>@endif</td></tr>
        @endforeach
      </tbody></table></div>
      @if($debt['count'] > $debt['list']->count())<p class="help">Showing {{ $debt['list']->count() }} of {{ $debt['count'] }}, longest overdue first.</p>@endif
    @else <p class="muted">Nobody owes you anything.</p> @endif
  </div>
  @endif
  @if($stock && $stock['products'])
  <div class="card"><h2>Inventory <span class="muted small">lowest first</span></h2>
    <div class="table-scroll"><table><thead><tr><th>Product</th><th class="right">In stock</th><th class="right">Reorder at</th><th></th></tr></thead><tbody>
      @foreach($stock['list'] as $row)
        <tr><td>@can('products.edit')<a href="{{ route('products.edit', $row['id']) }}">{{ $row['name'] }}</a>@else{{ $row['name'] }}@endcan</td>
          <td class="right">{{ $row['stock'] }}</td><td class="right muted">{{ $row['level'] }}</td>
          <td class="right"><span class="badge {{ $row['state'][0] }}">{{ $row['state'][1] }}</span></td></tr>
      @endforeach
    </tbody></table></div>
    <p class="help"><a href="{{ route('products.index') }}">All products →</a></p>
  </div>
  @endif
</div>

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
@endsection
