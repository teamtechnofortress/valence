@php $canEdit = auth()->user()->hasPermission('settings.edit'); @endphp
<h3 class="form-section" style="margin-top:0">Wholesale discount</h3>
<p class="muted">Set what management agreed. The company price stays the same; the discount is recorded on its own.
  Wholesale and walk-in customers can get it. Retail customers cannot.</p>
<form method="POST" action="{{ route('settings.update','discount_limits') }}">@csrf @method('PUT')
<label for="wholesale_max">Highest discount allowed (%)</label>
<input type="number" step="0.01" min="0" max="100" id="wholesale_max" name="wholesale_max" style="max-width:160px" value="{{ old('wholesale_max', $wholesale['max']) }}" @disabled(!$canEdit)>
<table><thead><tr><th>From this many crates/packs</th><th>Discount up to %</th></tr></thead><tbody>
@php $steps = old('tiers', array_pad($wholesale['tiers'], max(5, count($wholesale['tiers']) + 1), ['from' => '', 'percent' => ''])); @endphp
@foreach($steps as $i => $step)
  <tr><td><input type="number" step="any" min="0" name="tiers[{{ $i }}][from]" value="{{ $step['from'] ?? '' }}" aria-label="Quantity for step {{ $i + 1 }}" @disabled(!$canEdit)></td>
    <td><input type="number" step="0.01" min="0" name="tiers[{{ $i }}][percent]" value="{{ $step['percent'] ?? '' }}" aria-label="Percent for step {{ $i + 1 }}" @disabled(!$canEdit)></td></tr>
@endforeach</tbody></table>
<p class="help">Clear every row to switch this off.</p>
@if($canEdit)<div class="actions"><button class="btn primary">Save wholesale discount</button></div>@endif
</form>

<h3 class="form-section">Limits by role</h3>
<p class="muted">Used only while no wholesale steps are set above. Maximum discount % each role may give at the till. The server blocks anything above the signed-in role's limit.
  Defaults until confirmed: Owner 100%, Manager 10%, every other role 0%.</p>
<form method="POST" action="{{ route('settings.update','discount_limits') }}">@csrf @method('PUT')
<table><thead><tr><th>Role</th><th style="width:160px">Max discount %</th></tr></thead><tbody>
@foreach($roles as $r)
  <tr><td>{{ $r->name }}</td><td><input type="number" step="0.01" min="0" max="100" name="limits[{{ $r->id }}]" value="{{ old("limits.{$r->id}", $limits[$r->id] ?? 0) }}" @disabled(!$canEdit)></td></tr>
@endforeach</tbody></table>
@if($canEdit)<div class="actions"><button class="btn primary">Save</button></div>@endif
</form>
