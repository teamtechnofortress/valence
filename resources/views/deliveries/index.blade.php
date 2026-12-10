@extends('layouts.app')
@section('title', 'Deliveries')
@section('content')
@php $value = fn ($key) => $filters[$key] ?? ''; @endphp
<div class="page-head">
  <h1>Deliveries</h1>
  <div class="head-actions">
    @if($drivers->isNotEmpty())@can('deliveries.manage_drivers')<a class="btn" href="{{ route('settings.show', 'drivers') }}">Drivers</a>@endcan @endif
    @can('deliveries.manage')<a class="btn primary" href="{{ route('deliveries.create') }}">New Delivery</a>@endcan
  </div>
</div>

<div class="grid g4 stat-cards">
  @foreach($counts as $state => $count)
    <div class="card"><div class="stat-label">{{ $states[$state] }}</div><div class="stat" data-figure="{{ $state }}">{{ $count }}</div></div>
  @endforeach
</div>

<form class="card filters" method="GET" action="{{ route('deliveries.index') }}">
  <div><label for="f-q">Customer</label><input type="text" id="f-q" name="q" value="{{ $value('q') }}" placeholder="Name or phone"></div>
  @if($drivers->isNotEmpty())
  <div><label for="f-driver">Driver</label><select id="f-driver" name="driver"><option value="">All drivers</option><option value="none" @selected($value('driver') === 'none')>No driver</option>
    @foreach($drivers as $driver)<option value="{{ $driver->id }}" @selected($value('driver') === (string) $driver->id)>{{ $driver->name }}</option>@endforeach</select></div>
  @endif
  <div><label for="f-status">Status</label><select id="f-status" name="status"><option value="">All</option>
    @foreach($states as $key => $label)<option value="{{ $key }}" @selected($value('status') === $key)>{{ $label }}</option>@endforeach</select></div>
  <div><label for="f-from">From</label><input type="date" id="f-from" name="from" value="{{ $value('from') }}"></div>
  <div><label for="f-to">To</label><input type="date" id="f-to" name="to" value="{{ $value('to') }}"></div>
  <button class="btn">Filter</button>
  @if($filters)<a class="btn" href="{{ route('deliveries.index') }}">Reset</a>@endif
</form>

<div class="card table-scroll credit-list">
  <table>
    <thead><tr><th>Date</th><th>Order</th><th>Customer</th><th>Address</th>@if($drivers->isNotEmpty())<th>Driver</th><th>Vehicle</th>@endif<th>Status</th><th></th></tr></thead>
    <tbody>
    @forelse($deliveries as $delivery)
      @php [$tone, $word] = $delivery->badge(); @endphp
      <tr>
        <td>{{ fmt_date($delivery->delivery_date->toDateString().' 12:00') }}</td>
        <td><a href="{{ route('deliveries.show', $delivery) }}"><b>{{ $delivery->reference() }}</b></a></td>
        <td>{{ $delivery->customer?->name ?? 'Walk-in Customer' }}</td>
        <td>{{ $delivery->address ?: '—' }}</td>
        @if($drivers->isNotEmpty())<td>{{ $delivery->driverName() ?? '—' }}</td>
        <td>{{ $delivery->vehicleName() ?? '—' }}</td>@endif
        <td><span class="badge {{ $tone }}">{{ $word }}</span></td>
        <td class="right"><a class="btn sm" href="{{ route('deliveries.show', $delivery) }}">Open</a></td>
      </tr>
    @empty
      <tr><td colspan="{{ $drivers->isNotEmpty() ? 8 : 6 }}" class="muted" style="text-align:center;padding:24px">{{ $filters ? 'No deliveries match.' : 'No deliveries yet.' }}</td></tr>
    @endforelse
    </tbody>
  </table>
  @if($deliveries->hasPages())
  <div class="pager">
    <span class="muted small">{{ $deliveries->firstItem() }}–{{ $deliveries->lastItem() }} of {{ $deliveries->total() }}</span>
    @if($deliveries->previousPageUrl())<a class="btn sm" href="{{ $deliveries->previousPageUrl() }}">Previous</a>@endif
    @if($deliveries->nextPageUrl())<a class="btn sm" href="{{ $deliveries->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
</div>
@endsection
