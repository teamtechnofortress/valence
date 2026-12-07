@extends('layouts.app')
@section('title', 'Batches & Expiry')
@section('content')
<div class="page-head"><h1>Batches &amp; Expiry</h1></div>
@unless($tracking)<div class="banner info">Batch tracking is off, so only purchases where a batch number or expiry date was typed appear here. Turn on “Track batches” in Settings to number every delivery.</div>@endunless

<div class="grid g3 stat-cards">
  <div class="card"><div class="stat-label">Expiring within {{ $days }} days</div><div class="stat" data-figure="soon">{{ $soon }}</div></div>
  <div class="card"><div class="stat-label">Expired, still in stock</div><div class="stat" data-figure="expired">{{ $expired }}</div></div>
</div>

<form class="card filters" method="GET" action="{{ route('batches.index') }}">
  <div><label for="f-q">Search</label><input type="text" id="f-q" name="q" value="{{ $q }}" placeholder="Batch or product"></div>
  <div><label for="f-show">Show</label><select id="f-show" name="show">@foreach($options as $key => $label)<option value="{{ $key }}" @selected($show === $key)>{{ $label }}</option>@endforeach</select></div>
  <button class="btn">Filter</button>
</form>

<div class="card table-scroll credit-list">
  <table>
    <thead><tr><th>Batch</th><th>Product</th><th>Expiry</th><th>Status</th><th class="right">Received</th><th class="right">Likely left</th><th>Came in on</th></tr></thead>
    <tbody>
    @forelse($batches as $batch)
      @php [$tone, $word] = ['expired' => ['bad', 'Expired'], 'soon' => ['plan', 'Expiring soon'], 'ok' => ['ok', 'In stock'], 'gone' => ['off', 'Sold out']][$batch->state]; @endphp
      <tr>
        <td><b>{{ $batch->batch_no ?? '—' }}</b></td>
        <td>{{ $batch->product?->name }}{{ $batch->variant ? ' ('.$batch->variant->label().')' : '' }}</td>
        <td>{{ $batch->expiry_date ? fmt_date($batch->expiry_date->toDateString().' 12:00') : '—' }}</td>
        <td><span class="badge {{ $tone }}">{{ $word }}</span></td>
        <td class="right">{{ (float) $batch->quantity }} {{ $batch->product?->unit }}</td>
        <td class="right">{{ $batch->left }}</td>
        <td>
          @if($batch->supply)@can('purchase_orders.view')<a href="{{ route('supplies.show', $batch->supply) }}">{{ $batch->supply->number }}</a>@else{{ $batch->supply->number }}@endcan
          @else @can('purchases.view')<a href="{{ route('purchases.show', $batch->purchase_id) }}">{{ $batch->purchase?->number }}</a>@else{{ $batch->purchase?->number }}@endcan @endif
        </td>
      </tr>
    @empty
      <tr><td colspan="7" class="muted" style="text-align:center;padding:24px">No batches to show.</td></tr>
    @endforelse
    </tbody>
  </table>
  @if($batches->hasPages())
  <div class="pager">
    <span class="muted small">{{ $batches->firstItem() }}–{{ $batches->lastItem() }} of {{ $batches->total() }}</span>
    @if($batches->previousPageUrl())<a class="btn sm" href="{{ $batches->previousPageUrl() }}">Previous</a>@endif
    @if($batches->nextPageUrl())<a class="btn sm" href="{{ $batches->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
</div>
<p class="help">“Likely left” assumes the drinks that expire first are sold first; sales are not tracked batch by batch.</p>
@endsection
