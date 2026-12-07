@php $canEdit = auth()->user()->hasPermission('settings.edit'); $flags = ['is_required' => 'Required', 'show_on_list' => 'Show on list', 'print_on_receipt' => 'Print on receipts']; @endphp
<div class="table-scroll">
<table><thead><tr><th>Field name</th><th>Type</th><th>Dropdown choices</th>@foreach($flags as $label)<th>{{ $label }}</th>@endforeach<th></th></tr></thead><tbody>
@forelse($fields as $field)
  @php $fid = 'field-'.$field->id; @endphp
  <tr>
    <td><form id="{{ $fid }}" method="POST" action="{{ route('settings.fields.update', $field) }}">@csrf @method('PUT')</form>
      <input form="{{ $fid }}" type="text" name="label" value="{{ $field->label }}" @disabled(!$canEdit) required></td>
    <td>{{ \App\Models\CustomerField::TYPES[$field->type] }}</td>
    <td>@if($field->type === 'dropdown')<input form="{{ $fid }}" type="text" name="options" value="{{ implode(', ', $field->options) }}" @disabled(!$canEdit)>@else — @endif</td>
    @foreach($flags as $key => $label)<td><input form="{{ $fid }}" type="checkbox" name="{{ $key }}" value="1" aria-label="{{ $label }}" @checked($field->$key) @disabled(!$canEdit)></td>@endforeach
    <td class="right">@if($canEdit)
      <button form="{{ $fid }}" class="btn sm">Save</button>
      <form method="POST" action="{{ route('settings.fields.destroy', $field) }}" style="display:inline" onsubmit="return confirm('Remove this field? What was typed in it will no longer be shown.')">@csrf @method('DELETE')<button class="btn sm danger">Remove</button></form>
    @endif</td></tr>
@empty
  <tr><td colspan="7" class="muted">No custom fields yet.</td></tr>
@endforelse
</tbody></table>
</div>
@if($canEdit)
<h3 class="form-section">Add a field</h3>
<form method="POST" action="{{ route('settings.fields.store') }}" style="max-width:460px">@csrf
  <label for="cf-label">Field name <span class="req">*</span></label><input type="text" id="cf-label" name="label" value="{{ old('label') }}" maxlength="80" required>
  <label for="cf-type">Type</label><select id="cf-type" name="type">
    @foreach(\App\Models\CustomerField::TYPES as $key => $label)<option value="{{ $key }}" @selected(old('type') === $key)>{{ $label }}</option>@endforeach</select>
  <label for="cf-options">Dropdown choices</label><input type="text" id="cf-options" name="options" value="{{ old('options') }}" placeholder="Only for Dropdown, separated by commas">
  @foreach($flags as $key => $label)<label class="inline"><input type="checkbox" name="{{ $key }}" value="1"><span>{{ $label }}</span></label>@endforeach
  <div class="actions"><button class="btn primary">Add Field</button></div>
</form>
@endif
