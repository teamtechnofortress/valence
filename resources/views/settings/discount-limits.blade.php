@php $canEdit = auth()->user()->hasPermission('settings.edit'); @endphp
<p class="muted">Maximum discount % each role may give at the till. The server blocks anything above the signed-in role's limit.
  Defaults until confirmed: Owner 100%, Manager 10%, every other role 0%.</p>
<form method="POST" action="{{ route('settings.update','discount_limits') }}">@csrf @method('PUT')
<table><thead><tr><th>Role</th><th style="width:160px">Max discount %</th></tr></thead><tbody>
@foreach($roles as $r)
  <tr><td>{{ $r->name }}</td><td><input type="number" step="0.01" min="0" max="100" name="limits[{{ $r->id }}]" value="{{ old("limits.{$r->id}", $limits[$r->id] ?? 0) }}" @disabled(!$canEdit)></td></tr>
@endforeach</tbody></table>
@if($canEdit)<div class="actions"><button class="btn primary">Save</button></div>@endif
</form>
