@extends('layouts.app')
@section('title', 'Register History')
@section('content')
<div class="page-head"><h1>Cash Register</h1></div>
@include('registers._tabs')
<div class="card" style="overflow-x:auto">
  <table>
    <thead><tr><th>Opened</th><th>Staff</th><th>Store</th><th>Status</th><th class="right">Total Sales</th><th class="right">Expected</th><th class="right">Counted</th><th class="right">Variance</th></tr></thead>
    <tbody>
    @forelse($registers as $register)
      @php $closed = $register->status === 'closed'; $supervisor = auth()->user()->hasPermission('reports.view'); @endphp
      <tr>
        <td><a href="{{ $closed ? route('registers.show', $register) : route('registers.index') }}">{{ fmt_datetime($register->opened_at) }}</a></td>
        <td>{{ $register->openedBy->name }}@if($closed && $register->closed_by !== $register->opened_by)<div class="muted small">Closed by {{ $register->closedBy->name }}</div>@endif</td>
        <td>{{ $register->store?->name }}</td>
        <td><span class="badge {{ $closed ? 'off' : 'ok' }}">{{ $closed ? 'Closed' : 'Open' }}</span></td>
        {{-- While open, totals would give the cash figure away before the count. --}}
        <td class="right">{{ $closed || $supervisor ? money($register->total_sales) : '—' }}</td>
        <td class="right">{{ $closed ? money($register->expected) : '—' }}</td>
        <td class="right">{{ $closed ? money($register->counted) : '—' }}</td>
        <td class="right">@if($closed)<span class="badge {{ $register->varianceBadge()[0] }}">{{ $register->varianceBadge()[1] }}</span>@else — @endif</td>
      </tr>
    @empty
      <tr><td colspan="8" class="muted" style="text-align:center;padding:24px">No registers yet.</td></tr>
    @endforelse
    </tbody>
  </table>
  @if($registers->hasPages())
  <div class="pager">
    <span class="muted small">{{ $registers->firstItem() }}–{{ $registers->lastItem() }} of {{ $registers->total() }}</span>
    @if($registers->previousPageUrl())<a class="btn sm" href="{{ $registers->previousPageUrl() }}">Previous</a>@endif
    @if($registers->nextPageUrl())<a class="btn sm" href="{{ $registers->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
</div>
@endsection
