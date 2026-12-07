@extends('layouts.app')
@section('title', $driver->name)
@section('content')
@php
  $me = auth()->user();
  $qty = fn ($q) => rtrim(rtrim(number_format((float) $q, 3, '.', ''), '0'), '.');
  $label = fn ($method) => $method === 'Card' ? 'POS machine' : $method;
@endphp
<div class="page-head">
  <h1>{{ $driver->name }} <span class="muted small">{{ $driver->vehicle }}</span></h1>
  <div class="head-actions">
    <a class="btn" href="{{ route('accounts.index', ['date' => $date]) }}">Back</a>
    <form method="GET"><input type="date" name="date" value="{{ $date }}" aria-label="Day" onchange="this.form.submit()"></form>
  </div>
</div>

<div class="card"><h2>{{ $isToday ? 'Today' : fmt_date($date.' 12:00') }}</h2><table><tbody>
  <tr><td>Delivered</td><td class="right">{{ money($supplied) }}</td></tr>
  <tr><td>Sent back</td><td class="right">{{ money($returned) }}</td></tr>
  @foreach($methods as $method => $sum)<tr><td>Received by {{ $label($method) }}</td><td class="right">{{ money($sum) }}</td></tr>@endforeach
  <tr><td><b>Money received</b></td><td class="right"><b data-figure="received">{{ money($received) }}</b></td></tr>
  <tr><td>Unpaid on {{ $driver->name }} now</td><td class="right"><b data-figure="owed">{{ money($owed) }}</b></td></tr>
</tbody></table></div>

<div class="card table-scroll">
  <h2>Receive money</h2>
  @if($unpaid->isEmpty())
    <p class="muted">No unpaid orders for {{ $driver->name }}.</p>
  @else
  <form method="POST" action="{{ route('accounts.money', $driver) }}">@csrf
    <input type="hidden" name="token" value="{{ $token }}">
    <table class="money-in"><thead><tr><th>Customer</th><th class="right">Owed</th>@foreach($tenders as $t)<th>{{ $label($t) }}</th>@endforeach</tr></thead><tbody>
      @foreach($unpaid as $c)
        <tr><td><b>{{ $c->customer->name }}</b>
            <div class="muted small">@if($me->hasPermission('credits.view'))<a href="{{ route('credits.show', $c) }}">{{ $c->reference() }}</a>@else{{ $c->reference() }}@endif
              · {{ $c->sale->delivery?->isDelivered() ? 'unpaid at delivery' : 'not yet marked delivered' }}</div></td>
          <td class="right">{{ money($c->outstanding()) }}</td>
          @foreach($tenders as $t)
            <td><input type="text" inputmode="decimal" name="money[{{ $c->id }}][{{ $t }}]" value="{{ old("money.{$c->id}.{$t}") }}" aria-label="{{ $label($t) }} from {{ $c->customer->name }}" autocomplete="off"></td>
          @endforeach</tr>
      @endforeach
    </tbody></table>
    @if($needsCode)
      <label for="auth_code">Authorization code <span class="req">*</span></label>
      <div class="invoice-row"><input type="text" id="auth_code" name="auth_code" maxlength="10" autocomplete="off"><button class="btn sm" formaction="{{ route('accounts.code', $driver) }}">Email me a code</button></div>
    @endif
    <p class="help">Check the amounts: only the owner can remove a wrong payment.</p>
    <div class="actions"><button class="btn primary">Record money</button></div>
  </form>
  @endif
</div>

<div class="card table-scroll">
  <h2>Money received</h2>
  <table><thead><tr><th>Time</th><th>Customer</th><th>For</th><th>Method</th><th>Received by</th><th class="right">Amount</th></tr></thead><tbody>
    @forelse($payments as $p)
      <tr><td>{{ fmt_datetime($p->paid_at) }}</td><td>{{ $p->credit->customer->name }}</td>
        <td>@if($me->hasPermission('credits.view'))<a href="{{ route('credits.show', $p->credit) }}">{{ $p->credit->reference() }}</a>@else{{ $p->credit->reference() }}@endif</td>
        <td>{{ $label($p->method) }}</td><td>{{ $p->user->name }}</td><td class="right">{{ money($p->amount) }}</td></tr>
    @empty<tr><td colspan="6" class="muted">Nothing received on this day.</td></tr>@endforelse
  </tbody></table>
</div>

<div class="card table-scroll">
  <h2>Delivered</h2>
  <table><thead><tr><th>Customer</th><th>Order</th><th class="right">After returns</th><th class="right">Unpaid</th></tr></thead><tbody>
    @forelse($delivered as $d)
      <tr><td>{{ $d->customer?->name ?? 'Walk-in Customer' }}</td>
        <td>@if($me->hasPermission('deliveries.view'))<a href="{{ route('deliveries.show', $d) }}">{{ $d->reference() }}</a>@else{{ $d->reference() }}@endif</td>
        <td class="right">{{ money($d->sale->netTotal()) }}</td>
        <td class="right">{{ money((int) $d->sale->credit?->outstanding()) }}</td></tr>
    @empty<tr><td colspan="4" class="muted">Nothing marked delivered on this day.</td></tr>@endforelse
  </tbody></table>
</div>

@if($returns->isNotEmpty())
<div class="card table-scroll">
  <h2>Sent back</h2>
  <table><thead><tr><th>Customer</th><th>Drinks</th><th>Why</th><th class="right">Value</th></tr></thead><tbody>
    @foreach($returns as $r)
      <tr><td>{{ $r->customer?->name ?? 'Walk-in Customer' }}</td><td>{{ $r->items->map(fn ($i) => $qty($i->quantity).' × '.$i->name)->implode(', ') }}</td>
        <td>{{ \App\Models\SaleReturn::REASONS[$r->reason] }}</td><td class="right">{{ money($r->value) }}</td></tr>
    @endforeach
  </tbody></table>
</div>
@endif

@if($waiting->isNotEmpty())
<div class="card table-scroll">
  <h2>Still to deliver</h2>
  <table><tbody>@foreach($waiting as $d)<tr><td>{{ $d->customer?->name ?? 'Walk-in Customer' }}</td>
    <td>@if($me->hasPermission('deliveries.view'))<a href="{{ route('deliveries.show', $d) }}">{{ $d->reference() }}</a>@else{{ $d->reference() }}@endif</td></tr>@endforeach</tbody></table>
</div>
@endif
@endsection
