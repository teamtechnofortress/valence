@extends('layouts.app')
@section('title', 'Stock Adjustments')
@section('content')
<div class="page-head"><h1>Stock Adjustments</h1>
  @can('stock_adjustments.create')<a class="btn primary" href="{{ route('stock.reconcile') }}">New Stock Count</a>@endcan</div>

<nav class="tabs scroll-tabs" aria-label="Approval status">
  @foreach(\App\Models\StockCount::STATUSES as $key => $label)
    <a href="{{ route('stock.adjustments', ['status' => $key]) }}" @class(['tab', 'active' => $status === $key])>{{ $label }} ({{ $totals[$key] ?? 0 }})</a>
  @endforeach
</nav>

<div class="card table-scroll credit-list">
  <table>
    <thead><tr><th>Adjustment</th><th>Counted on</th><th>Counted by</th><th class="right">Products</th><th class="right">Value</th><th>{{ $status === 'rejected' ? 'Rejected by' : 'Approved by' }}</th><th></th></tr></thead>
    <tbody>
    @forelse($counts as $count)
      <tr>
        <td><a href="{{ route('stock.adjustments.show', $count) }}"><b>{{ $count->number }}</b></a></td>
        <td>{{ fmt_datetime($count->counted_at) }}</td>
        <td>{{ $count->counter->name }}</td>
        <td class="right">{{ $count->items_count }}<div class="small muted">{{ $count->different_count }} different</div></td>
        <td class="right">{{ money($count->variance_value) }}</td>
        <td>@if($count->status === 'pending')—@else{{ $count->auto_approved ? 'Automatic' : $count->decider?->name }}<div class="small muted">{{ fmt_datetime($count->decided_at) }}</div>@endif</td>
        <td class="right">@if($count->status === 'pending')<a class="btn sm" href="{{ route('stock.adjustments.show', $count) }}">Review</a>@endif</td>
      </tr>
    @empty
      <tr><td colspan="7" class="muted" style="text-align:center;padding:24px">Nothing here.</td></tr>
    @endforelse
    </tbody>
  </table>
  @if($counts->hasPages())
  <div class="pager">
    <span class="muted small">{{ $counts->firstItem() }}–{{ $counts->lastItem() }} of {{ $counts->total() }}</span>
    @if($counts->previousPageUrl())<a class="btn sm" href="{{ $counts->previousPageUrl() }}">Previous</a>@endif
    @if($counts->nextPageUrl())<a class="btn sm" href="{{ $counts->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
</div>
@endsection
