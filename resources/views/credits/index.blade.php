@extends('layouts.app')
@section('title', 'Credit Sales & Debts')
@section('content')
@php $value = fn ($key) => $filters[$key] ?? ''; $canPay = auth()->user()->hasPermission('credits.manage_payments') || auth()->user()->hasPermission('customers.pay_credit'); @endphp
<div class="page-head">
  <h1>Credit Sales &amp; Debts</h1>
  <div class="head-actions">
    <a class="btn" href="{{ route('credits.debtors') }}">Download Debtors List</a>
    @if($canPay)<a class="btn primary" href="{{ route('credits.debts.create') }}">Record a Debt (No Sale)</a>@endif
  </div>
</div>

<div class="grid g4 stat-cards">
  <div class="card"><div class="stat-label">Total credit sales</div><div class="stat" data-figure="total">{{ money($cards['total']) }}</div>@if($cards['returned'])<div class="small muted">{{ money($cards['returned']) }} since returned</div>@endif</div>
  <div class="card"><div class="stat-label">Outstanding on sales</div><div class="stat" data-figure="outstanding">{{ money($cards['outstanding']) }}</div></div>
  <div class="card"><div class="stat-label">Collected</div><div class="stat" data-figure="collected">{{ money($cards['collected']) }}</div><div class="small muted">Paid back on credit sales</div></div>
  <div class="card"><div class="stat-label">Debts (no sale)</div><div class="stat" data-figure="debts">{{ money($cards['debts']) }}</div><div class="small muted">{{ $cards['debtCount'] }} open</div></div>
  <div class="card"><div class="stat-label">Total owed to you</div><div class="stat" data-figure="owed">{{ money($cards['owed']) }}</div></div>
  <div class="card"><div class="stat-label">Overdue</div><div class="stat" data-figure="overdue">{{ money($cards['overdue']) }}</div></div>
  <div class="card"><div class="stat-label">Due today</div><div class="stat" data-figure="due-today">{{ money($cards['dueToday']) }}</div></div>
</div>

<form class="card filters" method="GET" action="{{ route('credits.index') }}">
  <div style="flex:1;min-width:200px"><label for="f-q">Search</label><input type="text" id="f-q" name="q" value="{{ $value('q') }}" placeholder="Name, phone, sale or debt number"></div>
  <div><label for="f-status">Payment status</label><select id="f-status" name="status"><option value="">All</option>
    @foreach($statuses as $key => $label)<option value="{{ $key }}" @selected($value('status') === $key)>{{ $label }}</option>@endforeach</select></div>
  <div><label for="f-from">From</label><input type="date" id="f-from" name="from" value="{{ $value('from') }}"></div>
  <div><label for="f-to">To</label><input type="date" id="f-to" name="to" value="{{ $value('to') }}"></div>
  <div style="width:110px"><label for="f-min">Min ₦</label><input type="text" inputmode="decimal" id="f-min" name="min" value="{{ $value('min') }}"></div>
  <div style="width:110px"><label for="f-max">Max ₦</label><input type="text" inputmode="decimal" id="f-max" name="max" value="{{ $value('max') }}"></div>
  <label class="inline"><input type="checkbox" name="owing" value="1" @checked($value('owing'))><span>Still owing only</span></label>
  <button class="btn">Filter</button>
  @if($filters)<a class="btn" href="{{ route('credits.index') }}">Reset</a>@endif
</form>

<div class="card table-scroll credit-list">
  <table>
    <thead><tr><th>Date</th><th>Reference</th><th>Name</th><th class="right">Amount</th><th class="right">Paid</th><th class="right">Returned</th><th class="right">Outstanding</th><th>Due</th><th>Status</th></tr></thead>
    <tbody>
    @forelse($credits as $credit)
      @php [$tone, $word] = $credit->state($today); @endphp
      <tr>
        <td>{{ fmt_date($credit->started_on?->toDateString().' 12:00') }}</td>
        <td><a href="{{ route('credits.show', $credit) }}"><b>{{ $credit->reference() }}</b></a>
          <div class="muted small">{{ $credit->isStandalone() ? ($credit->description ?: 'Debt, no sale') : 'Credit sale' }}</div></td>
        <td>{{ $credit->customer->name }}@if($credit->customer->isSalesman()) <span class="badge off">Salesman</span>@endif</td>
        <td class="right">{{ money($credit->amount_owed) }}</td>
        <td class="right">{{ money($credit->amount_paid) }}</td>
        <td class="right">{{ money($credit->amount_returned) }}</td>
        <td class="right"><b>{{ money($credit->outstanding()) }}</b></td>
        <td>{{ fmt_date($credit->due_date->toDateString().' 12:00') }}</td>
        <td><span class="badge {{ $tone }}">{{ $word }}</span></td>
      </tr>
    @empty
      <tr><td colspan="9" class="muted" style="text-align:center;padding:24px">{{ $filters ? 'Nothing matches these filters.' : 'Nobody has bought on credit and no debts are recorded.' }}</td></tr>
    @endforelse
    </tbody>
  </table>
  @if($credits->hasPages())
  <div class="pager">
    <span class="muted small">{{ $credits->firstItem() }}–{{ $credits->lastItem() }} of {{ $credits->total() }}</span>
    @if($credits->previousPageUrl())<a class="btn sm" href="{{ $credits->previousPageUrl() }}">Previous</a>@endif
    @if($credits->nextPageUrl())<a class="btn sm" href="{{ $credits->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
</div>
@endsection
