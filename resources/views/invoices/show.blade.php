@extends('layouts.app')
@section('title', $invoice->number)
@section('content')
@php
  [$tone, $word] = $invoice->state($today);
  $day = fn ($date) => fmt_date($date->toDateString().' 12:00');
  $user = auth()->user();
  $sale = $invoice->sale;
  $live = $invoice->isLive();
  $note = $invoice->deliveryNote;
  $share = "{$business->name}\nInvoice {$invoice->number}\n{$invoice->buyerName()}\n"
      .$lines->map(fn ($l) => (float) $l['quantity'].' × '.$l['name'].($l['bulk_unit'] ? " ({$l['bulk_unit']})" : '').' — '.money($l['line_total']))->implode("\n")
      .($sums ? "\nTotal: ".money($sums['total']) : '').($sale ? "\nBalance due: ".money($owed) : '')
      ."\nDue: ".$day($invoice->due_date)
      .($accounts ? "\n\nPay into:\n".collect($accounts)->map(fn ($a) => "{$a['bank']} · {$a['number']} · {$a['name']}")->implode("\n") : '')
      .($instructions ? "\n\n{$instructions}" : '');
@endphp
<div class="page-head">
  <h1>{{ $invoice->number }} <span class="badge {{ $tone }}">{{ $word }}</span></h1>
  <div class="head-actions">
    <a class="btn" href="{{ route('invoices.index') }}">Back</a>
    <a class="btn" href="{{ route('invoices.print', $invoice) }}" target="_blank">Print / PDF</a>
    @include('partials.share', ['pdf' => route('invoices.print', $invoice).'?pdf=1', 'name' => 'Invoice '.$invoice->number.'.pdf', 'text' => $share, 'phone' => $invoice->buyerPhone()])
    @if($user->hasPermission('invoices.edit') && ($invoice->isDraft() || $live))<a class="btn" href="{{ route('invoices.edit', $invoice) }}">Edit</a>@endif
  </div>
</div>

@if($problem)<div class="banner error">This draft cannot be issued: {{ $problem }}</div>@endif

<div class="grid g2">
  <div class="card"><table><tbody>
    <tr><td class="muted">{{ $invoice->isOneTime() ? 'One-time customer' : \App\Models\Customer::TYPES[$invoice->customer->type] }}</td><td>@if($invoice->isOneTime()){{ $invoice->buyerName() }}{{ $invoice->buyerPhone() ? ' · '.$invoice->buyerPhone() : '' }}@else @can('customers.view')<a href="{{ route('customers.show', $invoice->customer_id) }}">{{ $invoice->customer->name }}</a>@else{{ $invoice->customer->name }}@endcan @endif</td></tr>
    <tr><td class="muted">Invoice date</td><td>{{ $invoice->isDraft() ? 'Set when issued' : $day($invoice->invoice_date) }}</td></tr>
    <tr><td class="muted">Due</td><td>{{ $day($invoice->due_date) }}</td></tr>
    <tr><td class="muted">Order channel</td><td>{{ $invoice->order_channel }}</td></tr>
    <tr><td class="muted">Created by</td><td>{{ $invoice->user->name }}</td></tr>
    @if($invoice->notes)<tr><td class="muted">Notes</td><td style="white-space:pre-line">{{ $invoice->notes }}</td></tr>@endif
  </tbody></table></div>
  <div class="card"><table><tbody>
    <tr><td class="muted">Delivery note</td><td>
      @if($note)<a href="{{ route('delivery-notes.show', $note) }}"><b>{{ $note->number }}</b></a>
      @elseif($live && $user->hasPermission('invoices.create'))<form method="POST" action="{{ route('delivery-notes.store', $invoice) }}">@csrf<button class="btn sm">New delivery note</button></form>
      @elseif($invoice->isDraft()) Raised when the invoice is issued
      @else — @endif</td></tr>
    <tr><td class="muted">Deliver to</td><td>{{ ($note ? $note->delivery_address : $invoice->delivery_address) ?: 'Collected at the warehouse' }}</td></tr>
    @if($sale)
      <tr><td class="muted">Sale</td><td>@can('sales.view')<a href="{{ route('sales.show', $sale) }}">{{ $sale->number }}</a>@else{{ $sale->number }}@endcan</td></tr>
      <tr><td class="muted">Balance due</td><td><b>{{ money($owed) }}</b></td></tr>
    @endif
  </tbody></table>
  @if($sale?->credit && $owed > 0 && $user->hasPermission('credits.view'))<div class="actions"><a class="btn primary" href="{{ route('credits.show', $sale->credit) }}">Record Payment</a></div>@endif
  </div>
</div>

@if($sale) @include('deliveries._sale') @endif

<div class="card table-scroll">
  <h2>Items</h2>
  @include('invoices._lines')
  @if($invoice->customer_id)@include('crates._owed', ['customerId' => $invoice->customer_id])@endif
  @if($invoice->isDraft())<p class="help">Prices are taken on the day the invoice is issued.</p>@endif
</div>

@if($sale?->credit?->payments->isNotEmpty())
<div class="card table-scroll">
  <h2>Payments</h2>
  <table><thead><tr><th>Date</th><th>Method</th><th class="right">Amount</th></tr></thead><tbody>
    @foreach($sale->credit->payments->sortByDesc('id') as $payment)<tr><td>{{ fmt_datetime($payment->paid_at) }}</td><td>{{ $payment->method }}</td><td class="right">{{ money($payment->amount) }}</td></tr>@endforeach
  </tbody></table>
</div>
@endif

@if($accounts)
<div class="card table-scroll">
  <h2>Pay into</h2>
  <table><thead><tr><th>Name on account</th><th>Account number</th><th>Bank name</th></tr></thead><tbody>
    @foreach($accounts as $account)<tr><td>{{ $account['name'] }}</td><td><b>{{ $account['number'] }}</b></td><td>{{ $account['bank'] }}</td></tr>@endforeach
  </tbody></table>
</div>
@endif

@if($instructions)<div class="card"><h2>Payment instructions</h2><div style="white-space:pre-line">{{ $instructions }}</div></div>@endif

@if($invoice->isDraft() && ! $problem && $user->hasPermission('invoices.create'))
<form class="card" style="max-width:620px" method="POST" action="{{ route('invoices.issue', $invoice) }}">@csrf
  <h2>Issue this invoice</h2>
  <p class="help">The drinks leave stock, the customer owes the money and a delivery note is raised.</p>
  @if($needsCode)
    <label for="auth_code">Authorization code <span class="req">*</span></label>
    <div class="invoice-row"><input type="text" id="auth_code" name="auth_code" required maxlength="10" autocomplete="off"><button class="btn sm" formaction="{{ route('invoices.code') }}" formnovalidate>Email me a code</button></div>
  @endif
  <div class="actions"><button class="btn primary">Issue Invoice</button></div>
</form>
@endif

@if($live && $sale->moneyReceived() === 0 && $user->hasPermission('invoices.edit'))
<form class="card" style="max-width:620px" method="POST" action="{{ route('invoices.cancel', $invoice) }}">@csrf
  <h2>Cancel invoice</h2>
  <label class="inline"><input type="checkbox" name="confirm" value="1" required><span>The drinks are back in the warehouse (or never left). Put them back into stock and clear the debt.</span></label>
  <div class="actions"><button class="btn danger">Cancel Invoice</button></div>
</form>
@endif

@if($user->hasPermission('invoices.delete') && ! $live)
<form method="POST" action="{{ route('invoices.destroy', $invoice) }}" onsubmit="return confirm('Delete {{ $invoice->number }}?')">@csrf @method('DELETE')<button class="btn danger">Delete Invoice</button></form>
@endif
@endsection
