@extends('layouts.app')
@section('title', $purchase->number)
@section('content')
@php
  [$tone, $word] = $purchase->badge();
  $day = fn ($d) => $d ? fmt_date($d->toDateString().' 12:00') : '—';
  $user = auth()->user();
  $balance = $purchase->balance();
  $canReturn = $user->hasPermission('purchases.edit') && $purchase->items->contains(fn ($i) => (float) $i->returned_quantity < min((float) $i->quantity, $i->received()));
  $share = "{$purchase->supplier->name}\nPurchase {$purchase->number}".($purchase->invoice_no ? " · Invoice {$purchase->invoice_no}" : '')."\n"
      .$purchase->items->map(fn ($i) => (float) $i->quantity.' × '.$i->name.' ('.$i->unitLabel().') — '.money($i->line_total))->implode("\n")
      ."\nTotal: ".money($purchase->total)."\nBalance due: ".money(abs($balance))."\nDate: ".$day($purchase->purchase_date);
@endphp
<div class="page-head">
  <h1>{{ $purchase->number }} <span class="badge {{ $tone }}">{{ $word }}</span></h1>
  <div class="head-actions">
    <a class="btn" href="{{ route('purchases.index') }}">Back</a>
    <a class="btn" href="{{ route('purchases.print', $purchase) }}" target="_blank">View Invoice / PDF</a>
    @include('partials.share', ['pdf' => route('purchases.print', $purchase).'?pdf=1', 'name' => 'Purchase '.$purchase->number.'.pdf', 'text' => $share, 'phone' => $purchase->supplier->phone])
    @if($user->hasPermission('purchases.edit'))<a class="btn" href="{{ route('purchases.edit', $purchase) }}">Edit Purchase</a>@endif
    @if($canReturn)<a class="btn" href="{{ route('purchases.return', $purchase) }}">Return to Supplier</a>@endif
  </div>
</div>

<div class="card" style="max-width:620px"><table><tbody>
  <tr><td class="muted">Supplier</td><td>@can('suppliers.view')<a href="{{ route('suppliers.show', $purchase->supplier_id) }}">{{ $purchase->supplier->name }}</a>@else{{ $purchase->supplier->name }}@endcan</td></tr>
  <tr><td class="muted">Supplier's invoice</td><td>{{ $purchase->invoice_no }}</td></tr>
  @if($purchase->order)<tr><td class="muted">From order</td><td>@can('purchase_orders.view')<a href="{{ route('purchase-orders.show', $purchase->order) }}">{{ $purchase->order->number }}</a>@else{{ $purchase->order->number }}@endcan</td></tr>@endif
  <tr><td class="muted">Purchase date</td><td>{{ $day($purchase->purchase_date) }}</td></tr>
  <tr><td class="muted">Payment due</td><td>{{ $day($purchase->due_date) }}</td></tr>
  <tr><td class="muted">Store</td><td>{{ $purchase->store?->name ?? '—' }}</td></tr>
  <tr><td class="muted">Recorded by</td><td>{{ $purchase->user->name }}</td></tr>
  @if($purchase->notes)<tr><td class="muted">Notes</td><td style="white-space:pre-line">{{ $purchase->notes }}</td></tr>@endif
</tbody></table></div>

<div class="card" style="max-width:620px" id="supplier-invoice"><h2>Supplier's invoice</h2>
  @forelse($purchase->files ?? [] as $file)
    @php $link = route('purchases.files.show', [$purchase, $file['id']]); @endphp
    <div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-bottom:10px">
      <a href="{{ $link }}" target="_blank">
        @if(str_ends_with($file['id'], '.pdf'))<span class="btn sm">PDF</span>
        @else<img src="{{ $link }}" alt="Supplier's invoice, page {{ $loop->iteration }}" loading="lazy" style="width:90px;height:90px;object-fit:cover;border:1px solid var(--line);border-radius:8px">@endif
      </a>
      <div style="flex:1;min-width:160px;overflow-wrap:anywhere"><a href="{{ $link }}" target="_blank">View {{ $file['name'] }}</a>
        <div class="small muted">Added by {{ $file['by'] }}, {{ fmt_datetime(\Illuminate\Support\Carbon::parse($file['at'])) }}</div></div>
      @if($user->isOwner())
        <form method="POST" action="{{ route('purchases.files.destroy', [$purchase, $file['id']]) }}" onsubmit="return confirm('Remove this file for good?')">@csrf @method('DELETE')<button class="btn sm danger">Remove</button></form>
      @endif
    </div>
  @empty
    <p class="muted">No invoice has been uploaded for this purchase.</p>
  @endforelse
  @if($user->hasPermission('purchases.create') || $user->hasPermission('purchases.edit'))
    <form method="POST" action="{{ route('purchases.files.store', $purchase) }}" enctype="multipart/form-data">@csrf
      <label for="invoice_files">Add a photo or PDF</label>
      <input type="file" id="invoice_files" name="invoice_files[]" accept="image/jpeg,image/png,image/webp,application/pdf" multiple required>
      <div class="actions"><button class="btn primary">Upload</button></div>
    </form>
  @endif
</div>

<div class="card table-scroll"><h2>Items</h2>@include('purchases._items')</div>

<div class="card table-scroll"><h2>Payment history</h2>@include('purchases._payments')</div>

@if($purchase->returns->isNotEmpty())
<div class="card table-scroll"><h2>Sent back to supplier</h2>
  <table><thead><tr><th>Number</th><th>Date</th><th>What</th><th>Reason</th><th>By</th><th class="right">Value</th></tr></thead><tbody>
    @foreach($purchase->returns->sortByDesc('id') as $return)
      <tr><td>{{ $return->number }}</td><td>{{ fmt_datetime($return->returned_at) }}</td>
        <td>@foreach($return->items as $line)<div>{{ (float) $line->quantity }} × {{ $line->item->unitLabel() }} — {{ $line->item->name }}</div>@endforeach</td>
        <td>{{ \App\Models\PurchaseReturn::REASONS[$return->reason] }}{{ $return->note ? ' — '.$return->note : '' }}</td>
        <td>{{ $return->user->name }}</td><td class="right">{{ money($return->value) }}</td></tr>
    @endforeach
  </tbody></table>
</div>
@endif

@if($balance !== 0 && $user->hasPermission('purchases.edit'))
<div class="card" style="max-width:520px">
  <h2>{{ $balance > 0 ? 'Record a payment' : 'Record money received back' }}</h2>
  @if($needsCode)<form method="POST" action="{{ route('purchases.code') }}">@csrf<button class="btn sm">Email me an authorization code</button></form>@endif
  <form method="POST" action="{{ route('purchases.pay', $purchase) }}">@csrf
    <input type="hidden" name="token" value="{{ $token }}">
    <label for="amount">Amount (₦) <span class="req">*</span></label><input type="text" inputmode="decimal" id="amount" name="amount" value="{{ old('amount') }}" required autocomplete="off">
    <p class="help">Up to {{ money(abs($balance)) }}.</p>
    <label for="method">{{ $balance > 0 ? 'Paid by' : 'Received by' }}</label><select id="method" name="method">@foreach($tenders as $t)<option @selected(old('method') === $t)>{{ $t }}</option>@endforeach</select>
    <label for="reference">Reference</label><input type="text" id="reference" name="reference" value="{{ old('reference') }}" maxlength="100">
    @if($needsCode)<label for="auth_code">Authorization code <span class="req">*</span></label><input type="text" id="auth_code" name="auth_code" required autocomplete="off">@endif
    @if($hasTill)@include('purchases._till', ['label' => $balance > 0 ? 'This cash came out of the till' : 'This cash went into the till'])@endif
    <p class="help">Check the amount: a recorded payment cannot be edited.</p>
    <div class="actions"><button class="btn primary">{{ $balance > 0 ? 'Record Payment' : 'Record Money Received' }}</button></div>
  </form>
</div>
@endif
@if(auth()->user()->isOwner())
<form class="card" method="POST" action="{{ route('purchases.destroy', $purchase) }}" onsubmit="return confirm('Delete {{ $purchase->number }} for good? The drinks come out of stock again. This cannot be undone.')">
  @csrf @method('DELETE')
  <h2>Delete this purchase</h2>
  <p class="muted small">Only the Owner can do this. The purchase, its payments and its supplier's invoice files are removed for good, and the drinks it added leave the stock. Use it for a purchase entered by mistake or while testing.</p>
  @error('purchase')<p class="err">{{ $message }}</p>@enderror
  <button class="btn danger">Delete Purchase</button>
</form>
@endif
@endsection
