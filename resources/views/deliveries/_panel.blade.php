{{-- The driver and status of one delivery, with whatever this person may do next. Needs $delivery. --}}
@php
  $may = auth()->user()->hasPermission('deliveries.manage') && ! $delivery->isCancelled();
  $mayDriver = $may && (! $delivery->isDelivered() || auth()->user()->hasPermission('deliveries.reassign_delivered'));
  [$tone, $word] = $delivery->badge();
  // A business that keeps no drivers marks deliveries out and delivered without one.
  $tracking = \App\Models\Driver::where('is_active', true)->exists() || $delivery->driver_id;
  $steps = $tracking ? ['assigned', 'out'] : ['pending', 'assigned', 'out'];
  $choices = $mayDriver ? \App\Models\Driver::where('is_active', true)->orWhere('id', $delivery->driver_id)->orderBy('name')->get() : collect();
@endphp
<p><span class="badge {{ $tone }}" data-delivery-status>{{ $word }}</span>
  @if($delivery->out_at) <span class="muted small">Left {{ fmt_datetime($delivery->out_at) }}</span>@endif
  @if($delivery->delivered_at) <span class="muted small">· Delivered {{ fmt_datetime($delivery->delivered_at) }}</span>@endif</p>

@if(! $tracking)
@elseif($mayDriver && $choices->isNotEmpty())
  <form method="POST" action="{{ route('deliveries.driver', $delivery) }}">@csrf @method('PUT')
    <label for="driver-{{ $delivery->id }}">Assigned driver</label>
    <div class="invoice-row">
      <select id="driver-{{ $delivery->id }}" name="driver_id">
        @if(! in_array($delivery->status, ['out', 'delivered'], true))<option value="">No driver</option>@endif
        @foreach($choices as $driver)<option value="{{ $driver->id }}" @selected($delivery->driver_id === $driver->id)>{{ $driver->label() }}{{ $driver->is_active ? '' : ' (inactive)' }}</option>@endforeach
      </select>
      <button class="btn">Save driver</button>
    </div>
  </form>
@else
  <p><span class="muted">Driver:</span> {{ $delivery->driverName() ?? 'Not chosen yet' }}{{ $delivery->vehicleName() ? ' — '.$delivery->vehicleName() : '' }}</p>
  @if($mayDriver)<p class="help">Add drivers under <a href="{{ route('settings.show', 'drivers') }}">Settings → Drivers</a>.</p>@endif
@endif
@if($delivery->isDelivered() && $may && ! $mayDriver)<p class="help">Only the owner or a manager can change the driver of a delivered order.</p>@endif

@if($may && in_array($delivery->status, $steps, true))
  <form method="POST" action="{{ route('deliveries.status', $delivery) }}">@csrf
    <input type="hidden" name="to" value="{{ $delivery->status === 'out' ? 'delivered' : 'out' }}">
    <button class="btn primary">{{ $delivery->status === 'out' ? 'Mark Delivered' : 'Mark Out for Delivery' }}</button>
  </form>
@endif
@if($delivery->isCancelled())<p class="help">The sale is {{ $delivery->sale->status }}, so there is nothing to deliver.</p>@endif
