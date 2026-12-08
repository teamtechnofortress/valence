@extends('layouts.app')
@section('title', $customer->name)
@section('content')
<div class="page-head">
  <h1>{{ $customer->name }}</h1>
  <div class="head-actions">
    <a class="btn" href="{{ route('customers.index', $customer->isSalesman() ? ['tab' => 'all'] : []) }}">Back</a>
    @can('customers.edit')
      <a class="btn" href="{{ route('customers.edit', $customer) }}">Edit</a>
      <form method="POST" action="{{ route('customers.block', $customer) }}"
            onsubmit="return confirm('{{ $customer->isBlocked() ? 'Unblock this salesman?' : 'Block this salesman? They will not be able to buy on credit.' }}')">@csrf
        <input type="hidden" name="blocked" value="{{ $customer->isBlocked() ? 0 : 1 }}">
        <button class="btn {{ $customer->isBlocked() ? '' : 'danger' }}">{{ $customer->isBlocked() ? 'Unblock' : 'Block' }}</button>
      </form>
    @endcan
  </div>
</div>

@if($customer->isBlocked())<div class="banner error">Blocked: no new credit sales. Their history is kept.</div>@endif

<div class="grid g2">
  <div class="card"><h2>Details</h2>
    <table><tbody>
      <tr><td class="muted">Salesman ID</td><td>{{ $customer->code }}</td></tr>
      <tr><td class="muted">Type</td><td>{{ \App\Models\Customer::TYPES[$customer->type] }}</td></tr>
      <tr><td class="muted">Status</td><td>@include('customers._status', ['owes' => $outstanding > 0])</td></tr>
      <tr><td class="muted">Phone</td><td>{{ $customer->phone ?? '—' }}</td></tr>
      <tr><td class="muted">Email</td><td>{{ $customer->email ?? '—' }}</td></tr>
      <tr><td class="muted">Address</td><td>{{ $customer->address ?? '—' }}</td></tr>
      <tr><td class="muted">Price group</td><td>{{ \App\Models\Customer::PRICE_GROUPS[$customer->price_group] ?? 'Wholesale' }}</td></tr>
      <tr><td class="muted">Group</td><td>{{ $customer->group?->name ?? '—' }}</td></tr>
      @unless($customer->isSalesman())<tr><td class="muted">Salesman</td><td>{{ $customer->salesman?->name ?? '—' }}</td></tr>@endunless
      @foreach($fields as $field)
        <tr><td class="muted">{{ $field->label }}</td><td>{{ $field->display($customer->custom[$field->id] ?? null) }}</td></tr>
      @endforeach
    </tbody></table>
  </div>
  <div class="card"><h2>Balances</h2>
    @if($showCredit)<div class="stat-label">Owes on credit</div><div class="stat" data-figure="owes">{{ money($outstanding) }}</div>@endif
    <div class="stat-label" style="margin-top:14px">Store credit we hold for them</div><div class="stat">{{ money($customer->store_credit) }}</div>
  </div>
</div>

@if($showCrates) @include('crates._customer') @endif

@if($showCredit)
<div class="card table-scroll">
  <h2>Credit history</h2>
  <table>
    <thead><tr><th>Date</th><th>Sale / Debt</th><th class="right">Sale total</th><th class="right">Paid at sale</th><th class="right">Put on credit</th>
      <th class="right">Paid since</th><th class="right">Returned</th><th class="right">Still owes</th><th>Due</th><th>Status</th></tr></thead>
    <tbody>
    @forelse($credits as $credit)
      @php $left = $credit->outstanding(); @endphp
      <tr>
        <td>{{ fmt_date($credit->started_on?->toDateString().' 12:00') }}</td>
        <td><a href="{{ route('credits.show', $credit) }}">{{ $credit->reference() }}</a>@if($credit->isStandalone())<div class="muted small">Debt, no sale</div>@endif</td>
        <td class="right">{{ $credit->sale ? money($credit->sale->total) : '—' }}</td>
        <td class="right">@if($credit->sale){{ money($credit->sale->amount_paid) }}<div class="muted small">{{ $credit->sale->payments->pluck('method')->unique()->implode(', ') }}</div>@else — @endif</td>
        <td class="right">{{ money($credit->amount_owed) }}</td>
        <td class="right">{{ money($credit->amount_paid) }}</td>
        <td class="right">{{ money($credit->amount_returned) }}</td>
        <td class="right"><b>{{ money($left) }}</b></td>
        <td>{{ fmt_date($credit->due_date->toDateString().' 12:00') }}</td>
        @php [$tone, $word] = $credit->state(app(\App\Services\Credits::class)->today($customer->business_id)); @endphp
        <td><span class="badge {{ $tone }}">{{ $word }}</span></td>
      </tr>
    @empty
      <tr><td colspan="10" class="muted" style="text-align:center;padding:20px">Nothing bought on credit and no debts.</td></tr>
    @endforelse
    </tbody>
  </table>
</div>
@php $paid = $credits->flatMap(fn ($c) => $c->payments->map(fn ($p) => [$c, $p]))->sortByDesc(fn ($row) => $row[1]->id); @endphp
<div class="card table-scroll">
  <h2>Payments</h2>
  <table>
    <thead><tr><th>Date</th><th>Against</th><th>Method</th><th>Recorded by</th><th class="right">Amount</th></tr></thead>
    <tbody>
    @forelse($paid as [$credit, $payment])
      <tr><td>{{ fmt_datetime($payment->paid_at) }}</td><td><a href="{{ route('credits.show', $credit) }}">{{ $credit->reference() }}</a></td><td>{{ $payment->method }}</td><td>{{ $payment->user->name }}</td><td class="right">{{ money($payment->amount) }}</td></tr>
    @empty
      <tr><td colspan="5" class="muted" style="text-align:center;padding:20px">No payments yet.</td></tr>
    @endforelse
    </tbody>
  </table>
</div>
@endif
@endsection
