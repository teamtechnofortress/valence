@extends('layouts.app')
@php use App\Support\Money; @endphp
@section('title', $product->exists ? 'Edit Product' : 'Add Product')
@section('content')
<div class="page-head"><h1>{{ $product->exists ? 'Edit Product' : 'Add Product' }}</h1>
  <a class="btn" href="{{ route('products.index') }}">Back to products</a></div>

@unless($product->exists)
<div class="tabs" role="tablist">
  <button class="tab active" data-tab="single" type="button">Single Add</button>
  <button class="tab" data-tab="bulk" type="button">Bulk Add</button>
  <button class="tab" data-tab="csv" type="button">Import Excel</button>
</div>
@endunless

{{-- ============================ SINGLE ADD ============================ --}}
<div class="tab-panel active" id="panel-single">
<div class="card" style="max-width:720px">
<form method="POST" action="{{ $product->exists ? route('products.update',$product) : route('products.store') }}" enctype="multipart/form-data">
  @csrf @if($product->exists)@method('PUT')@endif

  <h3 class="form-section">Product information</h3>
  <label for="name">Name <span class="req">*</span></label>
  <input type="text" id="name" name="name" value="{{ old('name',$product->name) }}" required>

  <label for="description">Description</label>
  <textarea id="description" name="description" rows="2">{{ old('description',$product->description) }}</textarea>

  <div class="grid-2">
    <div><label for="sku">SKU</label>
      <input type="text" id="sku" name="sku" value="{{ old('sku',$product->sku) }}" placeholder="Auto-generated if left blank">
      <div class="help">Auto-generated, editable. Must be unique.</div></div>
    <div><label for="barcode">Barcode</label>
      <input type="text" id="barcode" name="barcode" value="{{ old('barcode',$product->barcode) }}"></div>
  </div>

  <div>
    <label for="category_id">Category</label>
    <select id="category_id" name="category_id" data-inline-add="category_new">
      <option value="">— None —</option>
      @foreach($categories as $c)<option value="{{ $c->id }}" @selected(old('category_id',$product->category_id)==$c->id)>{{ $c->name }}</option>@endforeach
      <option value="__new__">+ Add new category…</option>
    </select>
    <input type="text" name="category_new" class="inline-add-input" style="display:none;margin-top:6px" placeholder="New category name" value="{{ old('category_new') }}">
  </div>

  @unless($product->exists && $product->has_variants)
  <h3 class="form-section">Pricing &amp; stock</h3>
  <div class="grid-2">
    <div><label for="cost">Cost (₦)</label><input type="text" id="cost" name="cost" value="{{ old('cost', $product->exists ? Money::toInput($product->cost) : '') }}" placeholder="0.00"></div>
    <div><label for="selling_price">Selling Price (₦)</label><input type="text" id="selling_price" name="selling_price" value="{{ old('selling_price', $product->exists ? Money::toInput($product->selling_price) : '') }}" placeholder="0.00"></div>
  </div>
  <div class="grid-2">
    <div><label for="purchase_pack_size">Bought in packs of (leave 1 if bought the way it is sold)</label>
      <input type="text" id="purchase_pack_size" name="purchase_pack_size" inputmode="numeric" value="{{ old('purchase_pack_size', $product->exists ? $product->purchase_pack_size : 1) }}">
      <div class="help">For example a canned drink sold in packs of 6 but bought in cartons of 24 is 4. Recording a purchase of 100 cartons then adds 400 to stock.</div></div>
    <div><label for="purchase_pack_unit">What the bought pack is called</label>
      <input type="text" id="purchase_pack_unit" name="purchase_pack_unit" maxlength="50" value="{{ old('purchase_pack_unit', $product->purchase_pack_unit) }}" placeholder="Carton"></div>
  </div>
  <div class="grid-2">
    <div><label for="stock">Quantity in Stock</label>
      @if($lockStock)<input type="text" id="stock" value="{{ $product->displayStock() }}" disabled><div class="help">Change stock through Stock Count; a manager approves it.</div>
      @else<input type="text" id="stock" name="stock" value="{{ old('stock', $product->exists ? $product->displayStock() : '') }}" placeholder="0"><div class="help">Fractional quantities are allowed.</div>@endif</div>
    <div><label for="min_stock_level">Minimum Stock Level</label><input type="text" id="min_stock_level" name="min_stock_level" value="{{ old('min_stock_level', $product->exists ? rtrim(rtrim((string)$product->min_stock_level,'0'),'.') : '') }}" placeholder="0"></div>
  </div>
  @else
  <div class="help banner info">Pricing and stock for this product are managed per variant below.</div>
  @endunless

  <div class="grid-2">
    <div><label for="unit">Unit</label><select id="unit" name="unit">
      @foreach($units as $u)<option value="{{ $u }}" @selected(old('unit',$product->unit ?: 'Piece')===$u)>{{ $u }}</option>@endforeach
    </select></div>
    <div><label for="expiry_date">Expiry Date</label><input type="date" id="expiry_date" name="expiry_date" value="{{ old('expiry_date', optional($product->expiry_date)->toDateString()) }}"></div>
  </div>

  <label for="crate_type_id">Returnable crate</label>
  <select id="crate_type_id" name="crate_type_id">
    <option value="">— Not returnable —</option>
    @foreach($crateTypes as $t)<option value="{{ $t->id }}" @selected(old('crate_type_id',$product->crate_type_id)==$t->id)>{{ $t->name }}</option>@endforeach
  </select>
  <div class="help">If chosen, selling this drink by the crate adds the crates to what the customer owes. Crate types are set up in Settings → Crates &amp; Stock Count.</div>

  <label for="image">Product Image</label>
  @if($product->image_url)
    <div><img class="thumb" src="{{ $product->image_url }}" alt="Current picture"></div>
    <label class="inline"><input type="checkbox" name="remove_image" value="1"> Remove this picture</label>
  @endif
  <input type="file" id="image" name="image" accept="image/jpeg,image/png,image/gif,image/webp">
  <div class="help">Accepted formats: JPEG, PNG, JPG, GIF, WebP (Max 5MB)</div>

  <label for="status">Status</label>
  <select id="status" name="status">
    <option value="active" @selected(old('status',$product->status ?: 'active')==='active')>Active</option>
    <option value="inactive" @selected(old('status',$product->status)==='inactive')>Inactive</option>
  </select>

  {{-- Bulk pricing: sell by crate / pack / unit without breaking into singles --}}
  <h3 class="form-section">Bulk selling</h3>
  <label class="inline"><input type="checkbox" name="allow_bulk_sale" value="1" @checked(old('allow_bulk_sale',$product->allow_bulk_sale))> Allow bulk sale (crate / pack / carton)</label>
  <table class="mini" id="bulk-tiers">
    <thead><tr><th>Bulk unit</th><th>Units per bulk</th><th>Bulk price (₦)</th><th></th></tr></thead>
    <tbody>
      @php
        $tiers = old('bulk_unit') !== null
          ? collect(old('bulk_unit'))->map(fn ($u, $i) => [$u, old('units_per_bulk.'.$i), old('bulk_price.'.$i)])
          : ($product->exists ? $product->bulkPrices->map(fn ($t) => [$t->bulk_unit, $t->units_per_bulk, Money::toInput($t->price)]) : collect());
        if ($tiers->isEmpty()) $tiers = collect([[null, null, null]]);
      @endphp
      @foreach($tiers as [$unit, $per, $price])
      <tr>
        <td><select name="bulk_unit[]"><option value="">—</option>@foreach($bulkUnits as $bu)<option value="{{ $bu }}" @selected($unit===$bu)>{{ $bu }}</option>@endforeach</select></td>
        <td><input type="number" min="1" name="units_per_bulk[]" value="{{ $per }}" placeholder="e.g. 12"></td>
        <td><input type="text" name="bulk_price[]" value="{{ $price }}" placeholder="0.00"></td>
        <td><button type="button" class="btn sm danger" data-remove-row aria-label="Remove row">✕</button></td>
      </tr>
      @endforeach
    </tbody>
  </table>
  <button type="button" class="btn sm" id="add-bulk-tier">+ Add bulk price</button>

  @if($product->exists && $product->has_variants)
  <h3 class="form-section">Variants</h3>
  <table class="mini">
    <thead><tr><th>Variant</th><th>SKU</th><th>Barcode</th><th>Cost (₦)</th><th>Price (₦)</th><th>Stock</th></tr></thead>
    <tbody>
      @foreach($product->variants as $v)
      <tr>
        <td><b>{{ $v->label() }}</b></td>
        <td class="small">{{ $v->sku }}</td>
        <td><input type="text" name="variants[{{ $v->id }}][barcode]" value="{{ $v->barcode }}"></td>
        <td><input type="text" name="variants[{{ $v->id }}][cost]" value="{{ Money::toInput($v->cost) }}"></td>
        <td><input type="text" name="variants[{{ $v->id }}][selling_price]" value="{{ Money::toInput($v->selling_price) }}"></td>
        <td><input type="text" name="variants[{{ $v->id }}][stock]" value="{{ rtrim(rtrim((string)$v->stock,'0'),'.') }}" @disabled($lockStock) aria-label="Stock of {{ $v->label() }}"></td>
      </tr>
      @endforeach
    </tbody>
  </table>
  @endif

  <div class="actions"><button class="btn primary">{{ $product->exists ? 'Save changes' : 'Add product' }}</button>
    <a class="btn" href="{{ route('products.index') }}">Cancel</a></div>
</form>
</div>
</div>

@unless($product->exists)
{{-- ============================ BULK ADD ============================ --}}
<div class="tab-panel" id="panel-bulk">
<div class="card">
  <p class="muted">Add several simple products at once. Blank rows are ignored. Use Single Add for variants or bulk pricing.</p>
  <form method="POST" action="{{ route('products.store') }}">@csrf
    <table class="mini" id="bulk-rows">
      <thead><tr><th>Name</th><th>Category</th><th>Cost (₦)</th><th>Selling Price (₦)</th><th>Stock</th><th>Unit</th><th></th></tr></thead>
      <tbody>
        @for($i=0;$i<3;$i++)
        <tr>
          <td><input type="text" name="rows[{{ $i }}][name]"></td>
          <td><select name="rows[{{ $i }}][category_id]"><option value="">—</option>@foreach($categories as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select></td>
          <td><input type="text" name="rows[{{ $i }}][cost]" placeholder="0.00"></td>
          <td><input type="text" name="rows[{{ $i }}][selling_price]" placeholder="0.00"></td>
          <td><input type="text" name="rows[{{ $i }}][stock]" placeholder="0"></td>
          <td><select name="rows[{{ $i }}][unit]">@foreach($units as $u)<option value="{{ $u }}">{{ $u }}</option>@endforeach</select></td>
          <td><button type="button" class="btn sm danger" data-remove-row>✕</button></td>
        </tr>
        @endfor
      </tbody>
    </table>
    <button type="button" class="btn sm" id="add-bulk-row">+ Add row</button>
    <div class="actions"><button class="btn primary">Add products</button></div>
  </form>
</div>
</div>

{{-- ============================ IMPORT CSV ============================ --}}
<div class="tab-panel" id="panel-csv">
<div class="card" style="max-width:720px">
  <p>Upload an Excel file to add many products at once. <b>Rows sharing a Product Name merge into one product</b>, with the Color and Size columns becoming variant axes. The Images column accepts direct image URLs.</p>
  <p><a class="btn sm" href="{{ route('products.import.template') }}">⬇ Download Excel Template</a></p>
  <form method="POST" action="{{ route('products.import') }}" enctype="multipart/form-data">@csrf
    <label class="dropzone" id="dropzone" for="file">
      <b>Drag and drop your Excel file here</b><span class="muted small">or choose a file</span>
      <input type="file" id="file" name="file" accept=".xlsx,.csv" required>
    </label>
    <div class="help">Columns: {{ implode(', ', \App\Http\Controllers\ProductController::csvColumns()) }}.</div>
    <div class="actions"><button class="btn primary">Import products</button></div>
  </form>
</div>
</div>
@endunless

<script>
(function () {
  // Tabs
  document.querySelectorAll('.tab').forEach(function (t) {
    t.addEventListener('click', function () {
      document.querySelectorAll('.tab').forEach(x => x.classList.remove('active'));
      document.querySelectorAll('.tab-panel').forEach(x => x.classList.remove('active'));
      t.classList.add('active');
      document.getElementById('panel-' + t.dataset.tab).classList.add('active');
    });
  });
  // Excel drag and drop
  var zone = document.getElementById('dropzone');
  if (zone) {
    ['dragenter', 'dragover'].forEach(n => zone.addEventListener(n, e => { e.preventDefault(); zone.classList.add('over'); }));
    ['dragleave', 'drop'].forEach(n => zone.addEventListener(n, e => { e.preventDefault(); zone.classList.remove('over'); }));
    zone.addEventListener('drop', e => { if (e.dataTransfer.files.length) document.getElementById('file').files = e.dataTransfer.files; });
  }
  // Inline add (category): reveal text input when "+ Add new…" is chosen
  document.querySelectorAll('[data-inline-add]').forEach(function (sel) {
    var input = sel.parentNode.querySelector('.inline-add-input');
    function sync() { var on = sel.value === '__new__'; input.style.display = on ? '' : 'none'; if (!on) input.value = ''; }
    sel.addEventListener('change', sync); sync();
  });
  // Remove-row buttons
  document.addEventListener('click', function (e) {
    if (e.target.matches('[data-remove-row]')) {
      var tb = e.target.closest('tbody');
      if (tb && tb.querySelectorAll('tr').length > 1) e.target.closest('tr').remove();
      else if (tb) tb.querySelectorAll('input,select').forEach(el => el.value = '');
    }
  });
  // Add bulk price tier
  var addTier = document.getElementById('add-bulk-tier');
  if (addTier) addTier.addEventListener('click', function () {
    var tb = document.querySelector('#bulk-tiers tbody');
    var row = tb.querySelector('tr').cloneNode(true);
    row.querySelectorAll('input,select').forEach(i => i.value = '');
    tb.appendChild(row);
  });
  // Add bulk-add product row
  var addRow = document.getElementById('add-bulk-row');
  if (addRow) addRow.addEventListener('click', function () {
    var tb = document.querySelector('#bulk-rows tbody');
    var n = tb.querySelectorAll('tr').length;
    var row = tb.querySelector('tr').cloneNode(true);
    row.querySelectorAll('input,select').forEach(function (el) {
      if (el.name) el.name = el.name.replace(/rows\[\d+\]/, 'rows[' + n + ']');
      if (el.tagName === 'INPUT') el.value = '';
    });
    tb.appendChild(row);
  });
})();
</script>
@endsection
