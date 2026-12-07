@php $may = auth()->user()->hasPermission('settings.edit'); @endphp
<h3 class="form-section">Crate types</h3>
<div class="table-scroll">
<table class="drivers"><thead><tr><th>Name</th><th>Deposit (₦)</th><th></th></tr></thead><tbody>
@forelse($crateTypes as $type)
  @php $fid = 'crate-'.$type->id; @endphp
  <tr>
    <td><form id="{{ $fid }}" method="POST" action="{{ route('settings.crates.update', $type) }}">@csrf @method('PUT')</form>
      <input form="{{ $fid }}" type="text" name="name" value="{{ $type->name }}" aria-label="Crate type name" maxlength="120" required @disabled(!$may)></td>
    <td><input form="{{ $fid }}" type="text" name="deposit" value="{{ \App\Support\Money::toInput($type->deposit_value) }}" aria-label="Deposit" inputmode="decimal" @disabled(!$may)></td>
    <td class="right" style="white-space:nowrap">@if($may)
      <button form="{{ $fid }}" class="btn sm">Save</button>
      @if(! $type->entries_count && ! $type->products_count)<form method="POST" action="{{ route('settings.crates.destroy', $type) }}" style="display:inline" onsubmit="return confirm('Remove this crate type?')">@csrf @method('DELETE')<button class="btn sm danger">Remove</button></form>@endif
    @endif</td></tr>
@empty
  <tr><td colspan="3" class="muted">No crate types yet.</td></tr>
@endforelse
</tbody></table>
</div>
@if($may)
<form method="POST" action="{{ route('settings.crates.store') }}" style="max-width:460px">@csrf
  <label for="c-name">New crate type <span class="req">*</span></label><input type="text" id="c-name" name="name" value="{{ old('name') }}" maxlength="120" placeholder="e.g. 24-bottle crate" required>
  <label for="c-deposit">Deposit (₦)</label><input type="text" id="c-deposit" name="deposit" value="{{ old('deposit') }}" placeholder="0.00" inputmode="decimal">
  <div class="actions"><button class="btn primary">Add Crate Type</button></div>
</form>
@endif
<p class="help">The deposit is only noted here for now. It is not added to any sale.</p>
<p class="help">Then open each returnable drink under Products and pick its crate type. Crates are counted only for those drinks, when sold by the crate to a named customer.</p>
@if($untracked->isNotEmpty())
<div class="banner info">Sold by the crate but with no crate type, so their crates are not counted:
  @foreach($untracked as $product)@can('products.edit')<a href="{{ route('products.edit', $product) }}">{{ $product->name }}</a>@else{{ $product->name }}@endcan{{ $loop->last ? '.' : ', ' }}@endforeach</div>
@endif
<h3 class="form-section">Stock count</h3>
