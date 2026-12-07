@php $may = auth()->user()->hasPermission('deliveries.manage_drivers'); @endphp
<div class="table-scroll">
<table class="drivers"><thead><tr><th>Name</th><th>Phone</th><th>Vehicle</th><th>Active</th><th></th></tr></thead><tbody>
@forelse($drivers as $driver)
  @php $fid = 'driver-'.$driver->id; @endphp
  <tr>
    <td><form id="{{ $fid }}" method="POST" action="{{ route('settings.drivers.update', $driver) }}">@csrf @method('PUT')</form>
      <input form="{{ $fid }}" type="text" name="name" value="{{ $driver->name }}" aria-label="Name" maxlength="120" required @disabled(!$may)></td>
    <td><input form="{{ $fid }}" type="text" name="phone" value="{{ $driver->phone }}" aria-label="Phone" @disabled(!$may)></td>
    <td><input form="{{ $fid }}" type="text" name="vehicle" value="{{ $driver->vehicle }}" aria-label="Vehicle" maxlength="120" @disabled(!$may)></td>
    <td><input form="{{ $fid }}" type="checkbox" name="is_active" value="1" aria-label="Active" @checked($driver->is_active) @disabled(!$may)></td>
    <td class="right" style="white-space:nowrap">@if($may)
      <button form="{{ $fid }}" class="btn sm">Save</button>
      @if(! $driver->deliveries_count)<form method="POST" action="{{ route('settings.drivers.destroy', $driver) }}" style="display:inline" onsubmit="return confirm('Remove this driver?')">@csrf @method('DELETE')<button class="btn sm danger">Remove</button></form>@endif
    @endif</td></tr>
@empty
  <tr><td colspan="5" class="muted">No drivers yet.</td></tr>
@endforelse
</tbody></table>
</div>
@if($may)
<h3 class="form-section">Add a driver</h3>
<form method="POST" action="{{ route('settings.drivers.store') }}" style="max-width:460px">@csrf
  <label for="d-name">Name <span class="req">*</span></label><input type="text" id="d-name" name="name" value="{{ old('name') }}" maxlength="120" required>
  <label for="d-phone">Phone</label><input type="text" id="d-phone" name="phone" value="{{ old('phone') }}" placeholder="0803 123 4567">
  <label for="d-vehicle">Vehicle</label><input type="text" id="d-vehicle" name="vehicle" value="{{ old('vehicle') }}" maxlength="120" placeholder="e.g. Truck LAG-123-XY">
  <div class="actions"><button class="btn primary">Add Driver</button></div>
</form>
@else
<p class="help">Your role can see the drivers but not change them.</p>
@endif
