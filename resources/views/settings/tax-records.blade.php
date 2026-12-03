@php $canEdit = auth()->user()->hasPermission('settings.edit'); @endphp
<h3>Tax records</h3>
<p class="muted small">Name your taxes and set the rate per product or category. Nothing here is hard-coded — change the rate any time.</p>
<table><thead><tr><th>Name</th><th>Rate %</th><th>Scope</th><th>Default</th><th>Active</th><th></th></tr></thead><tbody>
@foreach($taxes as $t)
  @php $fid = 'tax-'.$t->id; @endphp
  <tr>
    <td><form id="{{ $fid }}" method="POST" action="{{ route('settings.tax.update',$t) }}">@csrf @method('PUT')</form>
      <input form="{{ $fid }}" type="text" name="name" value="{{ $t->name }}" @disabled(!$canEdit)></td>
    <td style="width:110px"><input form="{{ $fid }}" type="text" name="rate" value="{{ rtrim(rtrim($t->rate,'0'),'.') ?: '0' }}" @disabled(!$canEdit)></td>
    <td><select form="{{ $fid }}" name="scope" @disabled(!$canEdit)>@foreach(['business'=>'Whole business','product'=>'Per product','category'=>'Per category'] as $v=>$l)<option value="{{ $v }}" @selected($t->scope===$v)>{{ $l }}</option>@endforeach</select></td>
    <td><input form="{{ $fid }}" type="checkbox" name="is_default" value="1" @checked($t->is_default) @disabled(!$canEdit)></td>
    <td><input form="{{ $fid }}" type="checkbox" name="is_active" value="1" @checked($t->is_active) @disabled(!$canEdit)></td>
    <td>@if($canEdit)<button form="{{ $fid }}" class="btn sm">Save</button>@endif</td></tr>
@endforeach
@if($canEdit)
  <tr>
    <td><form id="tax-new" method="POST" action="{{ route('settings.tax.store') }}">@csrf</form>
      <input form="tax-new" type="text" name="name" placeholder="e.g. VAT" required></td>
    <td><input form="tax-new" type="text" name="rate" placeholder="e.g. 7.5" required></td>
    <td><select form="tax-new" name="scope"><option value="business">Whole business</option><option value="product">Per product</option><option value="category">Per category</option></select></td>
    <td><input form="tax-new" type="checkbox" name="is_default" value="1"></td><td><input form="tax-new" type="checkbox" name="is_active" value="1" checked></td>
    <td><button form="tax-new" class="btn sm primary">Add</button></td></tr>
@endif
</tbody></table>
@if($examples)
<div class="banner info" style="margin-top:14px"><b>Worked examples at {{ $examples['rate'] }}%</b> (uses your default tax record):<br>
  <b>Exclusive</b> — price + tax = total: {{ money(10000000) }} + {{ $examples['rate'] }}% = {{ money($examples['exclusive']['total']) }} (tax {{ money($examples['exclusive']['tax']) }}).<br>
  <b>Inclusive</b> — price already contains tax: a {{ money(10750000) }} price at {{ $examples['rate'] }}% contains {{ money($examples['inclusive']['tax']) }} tax (net {{ money($examples['inclusive']['net']) }}).</div>
@else<div class="banner info" style="margin-top:14px">Add and mark a default tax record to see worked examples.</div>@endif
<hr style="border:0;border-top:1px solid var(--line);margin:18px 0">
