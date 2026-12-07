@extends('layouts.app')
@section('title', 'Damaged Stock')
@section('content')
@php $value_ = fn ($key) => $filters[$key] ?? ''; @endphp
<div class="page-head"><h1>Damaged Stock</h1>
  @can('products.edit')<a class="btn primary" href="{{ route('damaged.create') }}">Record Damaged Stock</a>@endcan</div>

@if($waiting)
  <div class="banner info">{{ $waiting }} damaged {{ \Illuminate\Support\Str::plural('entry', $waiting) }} waiting for approval. Stock does not change until then.</div>
@endif

<div class="grid g3 stat-cards">
  <div class="card"><div class="stat-label">Records</div><div class="stat" data-figure="count">{{ number_format($count) }}</div></div>
  <div class="card"><div class="stat-label">Single units lost</div><div class="stat" data-figure="units">{{ rtrim(rtrim(number_format($units, 3), '0'), '.') }}</div></div>
  <div class="card"><div class="stat-label">Value lost (at cost)</div><div class="stat" data-figure="value">{{ money($value) }}</div></div>
</div>

<form class="card filters" method="GET" action="{{ route('damaged.index') }}">
  <div><label for="f-q">Product</label><input type="text" id="f-q" name="q" value="{{ $value_('q') }}"></div>
  <div><label for="f-from">From</label><input type="date" id="f-from" name="from" value="{{ $value_('from') }}"></div>
  <div><label for="f-to">To</label><input type="date" id="f-to" name="to" value="{{ $value_('to') }}"></div>
  <div><label for="f-sent">Sent back?</label><select id="f-sent" name="sent"><option value="">All</option>
    <option value="no" @selected($value_('sent') === 'no')>Still in store</option><option value="yes" @selected($value_('sent') === 'yes')>Sent back</option></select></div>
  <button class="btn">Filter</button>
  @if($filters)<a class="btn" href="{{ route('damaged.index') }}">Reset</a>@endif
</form>

@can('products.edit')
@if($suppliers->isEmpty())
  <div class="banner info">To send damaged drinks back to NBC, first add NBC under @can('suppliers.view')<a href="{{ route('suppliers.index') }}">Suppliers</a>@else Suppliers @endcan.</div>
@elseif($records->contains(fn ($r) => $r->status === 'approved' && ! $r->sent_back_on))
  <form id="send-back" class="card filters" method="POST" action="{{ route('damaged.send') }}">@csrf
    <div><label for="s-supplier">Send ticked drinks back to</label><select id="s-supplier" name="supplier_id" required>
      @unless($usual)<option value="">Choose a supplier</option>@endunless
      @foreach($suppliers as $supplier)<option value="{{ $supplier->id }}" @selected(old('supplier_id', $usual) == $supplier->id)>{{ $supplier->name }}</option>@endforeach
    </select></div>
    <div><label for="s-date">Date sent</label><input type="date" id="s-date" name="sent_back_on" value="{{ old('sent_back_on', $today) }}" max="{{ $today }}" required></div>
    <button class="btn primary">Mark as sent back</button>
    <p class="help" style="flex-basis:100%;margin:0">Stock does not change: these drinks left it when they were recorded. Do not also use Return to Supplier for them.</p>
  </form>
@endif
@endcan

<div class="card table-scroll credit-list">
  <table>
    <thead><tr>@can('products.edit')<th><input type="checkbox" aria-label="Tick all" onclick="document.querySelectorAll('.pick').forEach(box => box.checked = this.checked)"></th>@endcan<th>Number</th><th>Date</th><th>Product</th><th>Quantity</th><th>Reason</th><th class="right">Value</th><th>Recorded by</th><th>Status</th><th>Sent back</th></tr></thead>
    <tbody>
    @forelse($records as $record)
      <tr>
        @can('products.edit')<td>@if($record->status === 'approved' && ! $record->sent_back_on && $suppliers->isNotEmpty())<input type="checkbox" class="pick" form="send-back" name="records[]" value="{{ $record->id }}" aria-label="Send back {{ $record->number() }}">@endif</td>@endcan
        <td><b>{{ $record->number() }}</b></td>
        <td>{{ fmt_date($record->damaged_on->toDateString().' 12:00') }}</td>
        <td>{{ $record->name }}</td>
        <td>{{ (float) $record->quantity }} × {{ $record->unitLabel() }}</td>
        <td>{{ $record->reasonLabel() }}@if($record->saleReturn)<div class="small muted">{{ $record->saleReturn->number }}</div>@endif
          @if($record->note)<div class="small muted">{{ $record->note }}</div>@endif</td>
        <td class="right">{{ money($record->value) }}</td>
        <td>{{ $record->user->name }}</td>
        <td><span class="badge {{ \App\Models\DamagedStock::BADGES[$record->status] }}">{{ ucfirst($record->status) }}</span>
          @if($record->status === 'pending')@can('stock_adjustments.approve')
            <form method="POST" action="{{ route('damaged.approve', $record->id) }}">@csrf<button class="btn sm primary">Approve</button></form>
            <form method="POST" action="{{ route('damaged.reject', $record->id) }}">@csrf<button class="btn sm">Reject</button></form>
          @endcan @endif</td>
        <td>@if($record->sent_back_on){{ $record->supplier->name }}<div class="small muted">{{ fmt_date($record->sent_back_on->toDateString().' 12:00') }}</div>
          @can('products.edit')<form method="POST" action="{{ route('damaged.keep', $record->id) }}">@csrf<button class="btn sm">Undo</button></form>@endcan
          @elseif($record->status === 'approved')<span class="muted">Still in store</span>@else<span class="muted">—</span>@endif</td>
      </tr>
    @empty
      <tr><td colspan="10" class="muted" style="text-align:center;padding:24px">{{ $filters ? 'No records match.' : 'Nothing recorded as damaged.' }}</td></tr>
    @endforelse
    </tbody>
  </table>
  @if($records->hasPages())
  <div class="pager">
    <span class="muted small">{{ $records->firstItem() }}–{{ $records->lastItem() }} of {{ $records->total() }}</span>
    @if($records->previousPageUrl())<a class="btn sm" href="{{ $records->previousPageUrl() }}">Previous</a>@endif
    @if($records->nextPageUrl())<a class="btn sm" href="{{ $records->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
</div>

@if($crates->isNotEmpty())
<div class="card table-scroll">
  <h2>Damaged empty crates <span class="muted small">— {{ number_format($crates->sum('crates_damaged')) }} in total</span></h2>
  <table>
    <thead><tr><th>Date</th><th>Crate type</th><th class="right">Damaged</th><th>Customer</th><th>Note</th><th>Recorded by</th></tr></thead>
    <tbody>
    @foreach($crates as $entry)
      <tr><td>{{ fmt_date($entry->entry_date.' 12:00') }}</td><td>{{ $entry->crateType->name }}</td><td class="right">{{ number_format($entry->crates_damaged) }}</td>
        <td>{{ $entry->customer->name }}</td><td>{{ $entry->note ?? '—' }}</td><td>{{ $entry->user->name }}</td></tr>
    @endforeach
    </tbody>
  </table>
</div>
@endif
@endsection
