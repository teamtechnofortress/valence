@extends('layouts.app')
@section('title', $credit->reference())
@section('content')
@php
  [$tone, $word] = $credit->state($today);
  $canPay = auth()->user()->hasPermission('credits.manage_payments') || auth()->user()->hasPermission('customers.pay_credit');
  $day = fn ($date) => fmt_date($date->toDateString().' 12:00');
  $before = $credit->amount_paid - $credit->payments->sum('amount'); // paid before a debt was written down
@endphp
<div class="page-head">
  <h1>{{ $credit->reference() }} <span class="badge {{ $tone }}">{{ $word }}</span></h1>
  <div class="head-actions"><a class="btn" href="{{ route('credits.index') }}">Back</a></div>
</div>

@if($credit->isStandalone())<div class="banner upgrade">This is a debt, not a sale: no stock left the store and it is not counted as revenue or profit.</div>@endif

<div class="grid g2">
  <div class="card"><table><tbody>
    <tr><td class="muted">{{ \App\Models\Customer::TYPES[$credit->customer->type] }}</td><td>@can('customers.view')<a href="{{ route('customers.show', $credit->customer_id) }}">{{ $credit->customer->name }}</a>@else{{ $credit->customer->name }}@endcan</td></tr>
    <tr><td class="muted">Phone</td><td>{{ $credit->customer->phone ?? '—' }}</td></tr>
    <tr><td class="muted">Date</td><td>{{ $day($credit->started_on) }}</td></tr>
    <tr><td class="muted">Due</td><td>{{ $day($credit->due_date) }}</td></tr>
    @if($credit->sale)
      <tr><td class="muted">Sale</td><td>@can('sales.view')<a href="{{ route('sales.show', $credit->sale) }}">{{ $credit->sale->number }}</a>@else{{ $credit->sale->number }}@endcan · total {{ money($credit->sale->total) }}</td></tr>
      <tr><td class="muted">Paid at the sale</td><td>{{ money($credit->sale->amount_paid) }} {{ $credit->sale->payments->pluck('method')->unique()->implode(', ') }}</td></tr>
    @else
      <tr><td class="muted">What for</td><td>{{ $credit->description ?: '—' }}</td></tr>
      <tr><td class="muted">Notes</td><td style="white-space:pre-line">{{ $credit->notes ?: '—' }}</td></tr>
    @endif
  </tbody></table></div>
  <div class="card"><table><tbody>
    @if($credit->driver && $credit->outstanding() > 0)<tr><td>Unpaid at delivery, on</td><td class="right">{{ $credit->driver->name }}</td></tr>@endif
    <tr><td>Amount owed</td><td class="right">{{ money($credit->amount_owed) }}</td></tr>
    <tr><td>Paid</td><td class="right">{{ money($credit->amount_paid) }}</td></tr>
    @if($credit->amount_returned)<tr><td>Taken off by returns</td><td class="right">{{ money($credit->amount_returned) }}</td></tr>@endif
    <tr><td><b>Outstanding</b></td><td class="right"><b data-figure="outstanding">{{ money($credit->outstanding()) }}</b></td></tr>
  </tbody></table></div>
</div>

@if($credit->isStandalone() && $credit->status !== 'cancelled' && auth()->user()->isOwner())
<div class="card" style="max-width:520px">
  <h2>Change this debt</h2>
  <form method="POST" action="{{ route('credits.update', $credit) }}">@csrf @method('PUT')
    <label for="debt-amount">Amount owed (₦) <span class="req">*</span></label><input type="text" inputmode="decimal" id="debt-amount" name="amount" value="{{ old('amount', number_format($credit->amount_owed / 100, 2, '.', '')) }}" required>
    <label for="debt-date">Date <span class="req">*</span></label><input type="date" id="debt-date" name="started_on" value="{{ old('started_on', $credit->started_on->toDateString()) }}" max="{{ $today }}" required>
    <label for="debt-what">What for</label><input type="text" id="debt-what" name="description" value="{{ old('description', $credit->description) }}" maxlength="255">
    <div class="actions"><button class="btn primary">Save changes</button></div>
  </form>
  @if($credit->payments->isEmpty())
    <form method="POST" action="{{ route('credits.destroy', $credit) }}" onsubmit="return confirm('Delete this debt for good?')">@csrf @method('DELETE')<button class="btn sm danger">Delete debt</button></form>
  @endif
</div>
@endif

<div class="card table-scroll">
  <h2>Payments</h2>
  <table>
    <thead><tr><th>Date</th><th>Method</th><th>Recorded by</th><th>Note</th><th class="right">Amount</th>@if(auth()->user()->isOwner())<th></th>@endif</tr></thead>
    <tbody>
    @foreach($credit->payments->sortByDesc('id') as $payment)
      <tr><td>{{ fmt_datetime($payment->paid_at) }}</td><td>{{ $payment->method }}</td><td>{{ $payment->user->name }}</td><td>{{ $payment->note }}</td><td class="right">{{ money($payment->amount) }}</td>
        @if(auth()->user()->isOwner())<td class="right"><form method="POST" action="{{ route('credits.payments.remove', $payment) }}" onsubmit="const why = prompt('What was wrong with this payment?'); if (!why) return false; this.reason.value = why;">@csrf @method('DELETE')<input type="hidden" name="reason"><button class="btn sm danger">Wrong</button></form></td>@endif</tr>
    @endforeach
    @if($before > 0)<tr><td colspan="4" class="muted">Already paid when the debt was recorded</td><td class="right">{{ money($before) }}</td></tr>@endif
    @if($credit->payments->isEmpty() && $before <= 0)<tr><td colspan="5" class="muted" style="text-align:center;padding:20px">No payments yet.</td></tr>@endif
    </tbody>
  </table>
</div>

@if($canPay && $credit->outstanding() > 0)
<div class="card" style="max-width:520px">
  <h2>Record a payment</h2>
  @if($needsCode)
    <form method="POST" action="{{ route('credits.code') }}">@csrf<button class="btn sm">Email me an authorization code</button></form>
  @endif
  <form method="POST" action="{{ route('credits.pay', $credit) }}">@csrf
    <input type="hidden" name="token" value="{{ $token }}">
    <label for="amount">Amount (₦) <span class="req">*</span></label>
    <input type="text" inputmode="decimal" id="amount" name="amount" value="{{ old('amount') }}" required autocomplete="off">
    <p class="help">Up to {{ money($credit->outstanding()) }}.</p>
    <label for="method">Paid by</label>
    <select id="method" name="method">@foreach($tenders as $t)<option value="{{ $t }}" @selected(old('method') === $t)>{{ $t }}</option>@endforeach</select>
    <label for="note">Note</label><input type="text" id="note" name="note" value="{{ old('note') }}" maxlength="255">
    @if($needsCode)<label for="auth_code">Authorization code <span class="req">*</span></label><input type="text" id="auth_code" name="auth_code" required autocomplete="off">@endif
    <p class="help">Check the amount: only the owner can remove a wrong payment.</p>
    <div class="actions"><button class="btn primary">Record Payment</button></div>
  </form>
</div>
@endif
@endsection
