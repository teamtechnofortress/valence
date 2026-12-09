@php $canEdit = auth()->user()->hasPermission('settings.edit'); @endphp
<form method="POST" action="{{ route('settings.update','business') }}" enctype="multipart/form-data">@csrf @method('PUT')
<fieldset @disabled(!$canEdit) style="border:0;padding:0;margin:0">
  <label>Business ID</label><input type="text" value="{{ $business->code }}" disabled><div class="help">Read-only.</div>
  <label for="name">Business name <span class="req">*</span></label><input type="text" id="name" name="name" value="{{ old('name',$business->name) }}" required>
  <label for="logo">Company logo</label>
  @if($logo = $business->logoUrl())
    <div style="margin:6px 0"><img src="{{ $logo }}" alt="Company logo" style="max-height:90px;max-width:260px;border:1px solid var(--line);padding:6px;border-radius:8px;background:#fff"></div>
    <label class="inline"><input type="checkbox" name="remove_logo" value="1"> Remove this logo</label>
  @endif
  <input type="file" id="logo" name="logo" accept="image/png,image/jpeg,image/webp">
  <div class="help">Shown at the top of invoices, delivery notes and other printed documents. PNG, JPG or WebP, up to 2 MB.</div>
  <label for="type">Business type</label><select id="type" name="type">@foreach($types as $t)<option @selected(old('type',$business->type)===$t)>{{ $t }}</option>@endforeach</select>
  <div class="grid g2">
    <div><label for="email">Email</label><input type="email" id="email" name="email" value="{{ old('email',$business->email) }}"></div>
    <div><label for="phone">Phone</label><input type="text" id="phone" name="phone" value="{{ old('phone',$business->phone) }}" placeholder="0803 123 4567"></div>
  </div>
  <label for="street">Street</label><input type="text" id="street" name="street" value="{{ old('street',$business->street) }}" placeholder="e.g. 12 Allen Avenue">
  <div class="grid g3">
    <div><label for="city">City</label><input type="text" id="city" name="city" value="{{ old('city',$business->city) }}" placeholder="e.g. Ikeja"></div>
    <div><label for="state">State</label><select id="state" name="state"><option value="">—</option>@foreach($states as $s)<option @selected(old('state',$business->state)===$s)>{{ $s }}</option>@endforeach</select></div>
    <div><label>Country</label><input type="text" value="Nigeria" disabled></div>
  </div>
  <h3 style="margin-top:18px">Your store</h3>
  <label for="store_name">Store name <span class="req">*</span></label><input type="text" id="store_name" name="store_name" value="{{ old('store_name',$store?->name) }}" required>
  <div class="grid g2">
    <div><label for="store_address">Store address</label><input type="text" id="store_address" name="store_address" value="{{ old('store_address',$store?->address) }}" placeholder="e.g. 12 Allen Avenue, Ikeja, Lagos"></div>
    <div><label for="store_phone">Store phone</label><input type="text" id="store_phone" name="store_phone" value="{{ old('store_phone',$store?->phone) }}"></div>
  </div>
  <label class="inline" style="margin-top:14px"><input type="checkbox" name="product_variations" value="1" @checked(old('product_variations', app(\App\Services\Settings::class)->get($business,'product_variations')))> Product Variations</label>
</fieldset>
@if($canEdit)<div class="actions"><button class="btn primary">Save Changes</button></div>@endif
</form>
