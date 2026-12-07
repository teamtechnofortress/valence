@extends('layouts.app')
@section('title', 'Incoming Supply')
@section('content')
@php $user = auth()->user(); @endphp
<div class="page-head"><h1>Incoming Supply</h1></div>
<div class="banner info">Goods sent from your warehouse. Stock is added only when you accept them.</div>

<nav class="tabs scroll-tabs" aria-label="Supply status">
  <a href="{{ route('supplies.incoming') }}" @class(['tab', 'active' => ! $status])>All ({{ $counts->sum() }})</a>
  @foreach(\App\Models\Supply::STATUSES as $key => $label)
    <a href="{{ route('supplies.incoming', ['status' => $key]) }}" @class(['tab', 'active' => $status === $key])>{{ $label }} ({{ $counts[$key] ?? 0 }})</a>
  @endforeach
</nav>

<div class="card table-scroll credit-list">
  <table>
    <thead><tr><th>Supply</th><th>Sent</th><th>From</th><th>For order</th><th>Status</th><th class="right">Total</th><th></th></tr></thead>
    <tbody>
    @forelse($supplies as $supply)
      @php [$tone, $word] = $supply->badge(); @endphp
      <tr>
        <td><a href="{{ route('supplies.show', $supply) }}"><b>{{ $supply->number }}</b></a></td>
        <td>{{ fmt_date($supply->sent_date->toDateString().' 12:00') }}</td>
        <td>{{ $supply->from_name }}</td>
        <td><a href="{{ route('purchase-orders.show', $supply->order) }}">{{ $supply->order->number }}</a></td>
        <td><span class="badge {{ $tone }}">{{ $word }}</span></td>
        <td class="right">{{ money($supply->total) }}</td>
        <td class="right">@if($supply->status === 'sent' && $user->hasPermission('purchase_orders.receive'))<a class="btn sm" href="{{ route('supplies.show', $supply) }}">Check &amp; accept</a>@endif</td>
      </tr>
    @empty
      <tr><td colspan="7" class="muted" style="text-align:center;padding:24px">{{ $status ? 'None here.' : 'Nothing has been sent from the warehouse yet.' }}</td></tr>
    @endforelse
    </tbody>
  </table>
  @if($supplies->hasPages())
  <div class="pager">
    <span class="muted small">{{ $supplies->firstItem() }}–{{ $supplies->lastItem() }} of {{ $supplies->total() }}</span>
    @if($supplies->previousPageUrl())<a class="btn sm" href="{{ $supplies->previousPageUrl() }}">Previous</a>@endif
    @if($supplies->nextPageUrl())<a class="btn sm" href="{{ $supplies->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
</div>
@endsection
