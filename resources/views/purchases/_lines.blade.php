{{-- Product lines with a running total, for a purchase or an order. $paperwork (Record New Purchase) adds excise, batch, expiry and the supplier-invoice totals. --}}
<div id="rows">
  @foreach($rows as $i => $row)
  <div class="purchase-row {{ $paperwork ? 'receive' : '' }}">
    <div class="what"><label>Product</label><select name="items[{{ $i }}][what]" data-field="what"><option value="">Choose a product</option>
      @foreach($choices as $key => $choice)<option value="{{ $key }}" data-cost="{{ $choice['cost'] }}" @selected(($row['what'] ?? '') === $key)>{{ $choice['label'] }}</option>@endforeach</select></div>
    <div class="num"><label>Quantity</label><input type="text" inputmode="decimal" name="items[{{ $i }}][qty]" data-field="qty" value="{{ $row['qty'] ?? '' }}"></div>
    <div class="num wide"><label>Cost each (₦)</label><input type="text" inputmode="decimal" name="items[{{ $i }}][cost]" data-field="cost" value="{{ $row['cost'] ?? '' }}"></div>
    @if($paperwork)
      <div class="num wide"><label>Excise Tax Nig. (₦)</label><input type="text" inputmode="decimal" placeholder="each" name="items[{{ $i }}][excise]" data-field="excise" value="{{ $row['excise'] ?? '' }}"></div>
      <div class="num wide"><label>Batch number</label><input type="text" name="items[{{ $i }}][batch_no]" data-field="batch_no" value="{{ $row['batch_no'] ?? '' }}" maxlength="60" placeholder="{{ $trackBatches ? 'Auto' : 'Optional' }}"></div>
      @if($trackExpiry)<div class="date"><label>Expiry date @if($requireExpiry)<span class="req">*</span>@endif</label><input type="date" name="items[{{ $i }}][expiry_date]" data-field="expiry_date" value="{{ $row['expiry_date'] ?? '' }}"></div>@endif
    @endif
    <div class="line"><label>Line total</label><output data-line>₦0.00</output></div>
    <button type="button" class="btn sm remove-row" aria-label="Remove line">✕</button>
  </div>
  @endforeach
</div>
<button type="button" class="btn sm" id="add-row">+ Add product</button>

<div class="purchase-totals">
  <table class="mini" aria-live="polite">
    <tr><td>Total quantity</td><td class="right" id="s-qty"></td></tr>
@if($paperwork)
    <tr><td>Total Rebate Value Base</td><td class="right" id="s-sub"></td></tr>
    <tr><td>Excise Duty</td><td class="right" id="s-excise"></td></tr>
    <tr><td>VAT Base</td><td class="right" id="s-base"></td></tr>
    <tr><td>VAT Amount ({{ config('wholesale.purchase_vat') }}%)</td><td class="right" id="s-tax"></td></tr>
    <tr><td>WHT</td><td class="right">0%</td></tr>
    <tr><td>WHT Base</td><td class="right">₦0.00</td></tr>
    <tr><td>WHT Amount</td><td class="right">₦0.00</td></tr>
    <tr><td><b>Total Value with VAT, Excise &amp; WHT</b></td><td class="right"><b id="s-total"></b></td></tr>
  </table>
  <input type="hidden" id="tax_rate" name="tax_rate" value="{{ config('wholesale.purchase_vat') }}">
</div>
@else
    <tr><td>Subtotal</td><td class="right" id="s-sub"></td></tr>
    <tr><td><label for="tax_rate" style="margin:0;font-weight:400">Tax %</label></td><td class="right"><input type="text" inputmode="decimal" id="tax_rate" name="tax_rate" value="{{ old('tax_rate', $taxRate ?? '0') }}" style="width:90px;text-align:right"></td></tr>
    <tr><td>Tax</td><td class="right" id="s-tax"></td></tr>
    <tr><td><b>Total</b></td><td class="right"><b id="s-total"></b></td></tr>
  </table>
</div>
@endif

<script>
(function () {
  var rows = document.getElementById('rows'), next = {{ count($rows) + 100 }};
  function money(k) { return '₦' + (k / 100).toLocaleString('en-NG', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function num(v) { return parseFloat(String(v).replace(/[,₦\s]/g, '')) || 0; }
  function field(row, name) { return row.querySelector('[data-field="' + name + '"]'); }
  function totals() {
    var sub = 0, excise = 0, units = 0;
    rows.querySelectorAll('.purchase-row').forEach(function (row) {
      var milli = Math.round(num(field(row, 'qty').value) * 1000), each = field(row, 'excise');
      var line = Math.floor((Math.round(num(field(row, 'cost').value) * 100) * milli + 500) / 1000);
      sub += line;
      units += milli;
      if (each) excise += Math.floor((Math.round(num(each.value) * 100) * milli + 500) / 1000);
      row.querySelector('[data-line]').textContent = money(line);
    });
    var base = sub + excise;
    var tax = Math.round(base * Math.round(num(document.getElementById('tax_rate').value) * 1000) / 100000);
    document.getElementById('s-qty').textContent = (units / 1000).toLocaleString('en-NG', { maximumFractionDigits: 3 });
    document.getElementById('s-sub').textContent = money(sub);
    if (document.getElementById('s-excise')) {
      document.getElementById('s-excise').textContent = money(excise);
      document.getElementById('s-base').textContent = money(base);
    }
    document.getElementById('s-tax').textContent = money(tax);
    document.getElementById('s-total').textContent = money(base + tax);
  }
  document.getElementById('add-row').addEventListener('click', function () {
    var copy = rows.querySelector('.purchase-row').cloneNode(true), i = next++;
    copy.querySelectorAll('[data-field]').forEach(function (el) { el.name = 'items[' + i + '][' + el.dataset.field + ']'; el.value = ''; });
    rows.appendChild(copy);
    totals();
  });
  rows.addEventListener('click', function (e) {
    if (!e.target.classList.contains('remove-row')) return;
    var row = e.target.closest('.purchase-row');
    if (rows.children.length > 1) row.remove(); else row.querySelectorAll('[data-field]').forEach(function (el) { el.value = ''; });
    totals();
  });
  // Offer what one cost last time; it can be typed over.
  rows.addEventListener('change', function (e) {
    if (e.target.dataset.field === 'what') {
      var cost = Number(e.target.selectedOptions[0].dataset.cost) || 0;
      field(e.target.closest('.purchase-row'), 'cost').value = cost ? (cost / 100).toFixed(2) : '';
    }
    totals();
  });
  rows.addEventListener('input', totals);
  document.getElementById('tax_rate').addEventListener('input', totals);
  totals();
})();
</script>
