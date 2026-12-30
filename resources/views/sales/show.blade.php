@extends('layouts.app')
@section('title', $sale->number)
@section('content')
@php $qty = fn ($q) => rtrim(rtrim((string) $q, '0'), '.'); @endphp
<div class="page-head">
  <h1>{{ $sale->number }}
    <span class="badge {{ $sale->statusBadge()[0] }}">{{ $sale->statusBadge()[1] }}</span></h1>
  @if($sale->invoice)<span class="muted">Invoice @can('invoices.view')<a href="{{ route('invoices.show', $sale->invoice) }}">{{ $sale->invoice->number }}</a>@else{{ $sale->invoice->number }}@endcan</span>@endif
  <div style="display:flex;gap:8px">
    <a class="btn" href="{{ route('sales.index') }}">Back to Sales History</a>
    <a class="btn" href="{{ route('sales.receipt', $sale) }}">Receipt</a>
    @if($sale->status === 'completed' && $sale->source !== 'import')
      @can('returns.create')<a class="btn" href="{{ route('sales.returns.create', ['sale' => $sale->id]) }}">Return / Cancel items</a>@endcan
    @endif
  </div>
</div>

@if($sale->refund)
<div class="card" id="refund-record">
  <h2>Refund</h2>
  <table class="mini">
    <tr><td>Refunded on</td><td>{{ fmt_datetime($sale->refund->refunded_at) }} by {{ $sale->refund->user->name }}</td></tr>
    <tr><td>Money returned</td><td><b>{{ money($sale->refund->amount) }}</b>{{ $sale->refund->method ? ' by '.$sale->refund->method : '' }}</td></tr>
    <tr><td>Reason</td><td>{{ $sale->refund->reason }}</td></tr>
  </table>
</div>
@endif

@if($sale->returns->isNotEmpty())
<div class="card" id="sale-returns">
  <h2>Returns</h2>
  <table class="mini">
    @foreach($sale->returns as $return)
      <tr>
        <td>@can('returns.view')<a href="{{ route('sales.returns.show', $return) }}">{{ $return->number }}</a>@else{{ $return->number }}@endcan</td>
        <td>{{ fmt_datetime($return->returned_at) }} by {{ $return->user->name }}</td>
        <td>{{ \App\Models\SaleReturn::STATUSES[$return->status] }}</td>
        <td>{{ $return->settlement() }}</td>
      </tr>
    @endforeach
  </table>
</div>
@endif

<div class="card">
  <div class="grid g3">
    <div><div class="stat-label">Date</div>{{ fmt_datetime($sale->sold_at) }}{{ $sale->is_backdated && $sale->source !== 'import' ? ' (back-dated)' : '' }}</div>
    <div><div class="stat-label">{{ $sale->customer?->isSalesman() ? 'Salesman' : 'Customer' }}</div>{{ $sale->customer?->name ?? 'Walk-in Customer' }}{{ $sale->customer?->phone ? ' · '.$sale->customer->phone : '' }}</div>
    <div><div class="stat-label">{{ $sale->source === 'import' ? 'Imported by' : 'Sold by' }}</div>{{ $sale->user->name }}{{ $sale->store ? ' · '.$sale->store->name : '' }}</div>
  </div>
  @if($sale->note)<p class="muted">{{ $sale->note }}</p>@endif
  @if($sale->accountant_note)<p class="muted"><b>Accountant's note:</b> {{ $sale->accountant_note }}</p>@endif
</div>

<div class="card" style="overflow-x:auto">
  <table>
    <thead><tr><th>Item</th><th>Quantity</th><th>Unit price</th><th class="right">Line total</th></tr></thead>
    <tbody>
    @foreach($sale->items as $item)
      <tr>
        <td>{{ $item->name }}</td>
        <td>{{ $qty($item->quantity) }}{{ $item->bulk_unit ? ' '.$item->bulk_unit.' of '.$item->units_per_bulk : '' }}</td>
        <td>{{ money($item->unit_price) }}@if($item->unit_price !== $item->list_price) <span class="muted small">(list {{ money($item->list_price) }})</span>@endif</td>
        <td class="right">{{ money($item->line_total) }}</td>
      </tr>
    @endforeach
    </tbody>
    <tfoot><tr><td><b>Total items</b></td><td><b>{{ $qty(number_format($sale->items->sum('quantity'), 3, '.', '')) }}</b></td><td colspan="2"></td></tr></tfoot>
  </table>
  <table class="mini" style="max-width:360px;margin-left:auto">
    <tr><td>Subtotal</td><td class="right">{{ money($sale->subtotal) }}</td></tr>
    @if($sale->discount)<tr><td>Discount</td><td class="right">-{{ money($sale->discount) }}</td></tr>@endif
    @if($sale->tax)<tr><td>{{ $sale->tax_name ?? 'Tax' }}{{ $sale->tax_mode === 'inclusive' ? ' (included)' : '' }}</td><td class="right">{{ money($sale->tax) }}</td></tr>@endif
    <tr><td><b>Total</b></td><td class="right"><b>{{ money($sale->total) }}</b></td></tr>
    @if($sale->returned_total)
      <tr><td>Less returns</td><td class="right">-{{ money($sale->returned_total) }}</td></tr>
      <tr><td><b>Net total</b></td><td class="right"><b>{{ money($sale->netTotal()) }}</b></td></tr>
    @endif
    @foreach($sale->payments as $payment)<tr><td>{{ $payment->is_deposit ? 'Extra kept as balance' : 'Paid' }} — {{ $payment->method }}</td><td class="right">{{ money($payment->amount) }}</td></tr>@endforeach
    @if($sale->credit)
      @foreach($sale->credit->payments as $payment)<tr><td>Paid later — {{ $payment->method }} <span class="muted small">{{ fmt_date($payment->paid_at) }}</span></td><td class="right">{{ money($payment->amount) }}</td></tr>@endforeach
      @if($sale->credit->status === 'cancelled')
        <tr><td>Balance owed</td><td class="right">{{ $sale->isRefunded() ? 'Cancelled by refund' : 'Cancelled' }}</td></tr>
      @else
        <tr><td><b>Balance owed</b> <span class="muted small">due {{ fmt_date($sale->credit->due_date->toDateString().' 12:00') }}</span></td><td class="right"><b>{{ money($sale->credit->outstanding()) }}</b></td></tr>
        @can('credits.view')<tr><td colspan="2" class="right"><a href="{{ route('credits.show', $sale->credit) }}">{{ $sale->credit->outstanding() > 0 ? 'Payments / record a payment →' : 'Payments →' }}</a></td></tr>@endcan
      @endif
    @endif
  </table>
</div>

@include('deliveries._sale')

@if($canRefund)
<form class="card" method="POST" action="{{ route('sales.refund', $sale) }}" id="refund-form">
  @csrf
  <h2>Refund this sale</h2>
  <p>The whole sale is reversed: its items go back into stock
    @if($received > 0) and <b>{{ money($received) }}</b> is returned to the customer.
      @if($sale->payments->where('method', \App\Services\Checkout::STORE_CREDIT)->isNotEmpty()) Anything paid with store credit goes back as store credit. @endif
    @else. Nothing was paid, so no money is returned. @endif
    @if($sale->credit?->outstanding() > 0) The balance of {{ money($sale->credit->outstanding()) }} owed is cancelled. @endif
  </p>
  @if($received > 0)
    <label for="refund-method">Money returned by</label>
    <select id="refund-method" name="method" style="max-width:280px">
      @foreach($tenders as $t)<option value="{{ $t }}" @selected(old('method', $sale->payments->first()?->method) === $t)>{{ $t }}</option>@endforeach
    </select>
  @endif
  <label for="refund-reason">Reason <span class="req">*</span></label>
  <textarea id="refund-reason" name="reason" rows="2" maxlength="500" required>{{ old('reason') }}</textarea>
  <label class="inline"><input type="checkbox" name="confirm" value="1" required> I confirm this refund. It cannot be undone.</label>
  <button class="btn danger">Process Refund</button>
</form>
@elseif($sale->source === 'import')
  <p class="muted small">Imported sales are historical records and cannot be refunded.</p>
@endif
@if(auth()->user()->isOwner())
<form class="card" method="POST" action="{{ route('sales.destroy', $sale) }}" id="delete-form" onsubmit="return confirm('Delete {{ $sale->number }} for good? This cannot be undone.')">
  @csrf @method('DELETE')
  <h2>Delete this sale</h2>
  <p class="muted small">Only the Owner can do this. The sale is removed for good{{ $sale->status === 'completed' ? ' and its drinks go back into stock' : '' }}. Use it for sales made while testing; for a real sale, use Refund.</p>
  @error('sale')<p class="err">{{ $message }}</p>@enderror
  <button class="btn danger">Delete Sale</button>
</form>
@endif
@endsection
