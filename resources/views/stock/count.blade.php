@extends('layouts.app')
@section('title', 'Stock Count')
@section('content')
@php $trim = fn ($q) => rtrim(rtrim(number_format((float) $q, 3, '.', ''), '0'), '.') ?: '0'; @endphp
<div class="page-head"><h1>Stock Count</h1>
  @can('stock_adjustments.view')<a class="btn" href="{{ route('stock.adjustments') }}">Stock Adjustments</a>@endcan</div>
<div class="banner info">Count what is physically there and type it in. Saving does <b>not</b> change stock: the count waits for an owner or manager to approve it. Leave a product empty if you did not count it.</div>
@if($draft)<div class="banner info">You are continuing your saved draft.</div>@endif

<form class="card" method="POST" action="{{ route('stock.reconcile.store') }}" id="count-form">@csrf
  <input type="hidden" name="token" value="{{ old('token', $token) }}">
  <label for="find">Find a product</label><input type="text" id="find" placeholder="Name or SKU" autocomplete="off">
  <div class="table-scroll">
  <table class="count-table">
    <thead><tr><th>Product</th><th class="right">Recorded</th><th>Counted (physical)</th><th class="right">Variance</th><th class="right">Value</th></tr></thead>
    <tbody>
    @forelse($sheet as $key => $row)
      @php $old = $drafted->get($key); $busy = isset($waiting[$key]); @endphp
      <tr data-row data-name="{{ mb_strtolower($row['name'].' '.$row['sku']) }}" data-recorded="{{ (float) ($old?->recorded ?? $row['stock']) }}" data-now="{{ (float) $row['stock'] }}"
          data-draft="{{ $old ? (float) $old->counted : '' }}" data-cost="{{ $row['cost'] }}">
        <td><b>{{ $row['name'] }}</b><div class="small muted">{{ $row['sku'] }} · {{ $row['unit'] }}</div>
          @if($busy)<div class="small muted">Already waiting for approval</div>@endif</td>
        <td class="right" data-recorded-cell>{{ $trim($old?->recorded ?? $row['stock']) }}</td>
        <td><input type="text" inputmode="decimal" name="counted[{{ $key }}]" value="{{ old('counted.'.$key, $old ? $trim($old->counted) : '') }}" aria-label="Counted {{ $row['name'] }}" autocomplete="off" @disabled($busy)></td>
        <td class="right" data-variance>—</td>
        <td class="right" data-value>—</td>
      </tr>
    @empty
      <tr><td colspan="5" class="muted" style="text-align:center;padding:24px">Add your drinks under Products first.</td></tr>
    @endforelse
    </tbody>
  </table>
  </div>
  <p class="count-summary" aria-live="polite"><b id="counted-of"></b><span>Total variance value <b id="total-value"></b></span></p>
  <label for="note">Note</label><input type="text" id="note" name="note" maxlength="500" value="{{ old('note', $draft?->note) }}">
  <div class="actions">
    <button class="btn" name="action" value="draft">Save Draft</button>
    <button class="btn primary" name="action" value="save">Save</button>
  </div>
</form>
@if($draft)
<form method="POST" action="{{ route('stock.reconcile.discard') }}" onsubmit="return confirm('Clear your draft count?')">@csrf @method('DELETE')<button class="btn sm danger">Discard draft</button></form>
@endif

<script>
(function () {
  var rows = Array.prototype.slice.call(document.querySelectorAll('[data-row]'));
  function money(k) { return (k < 0 ? '-' : '') + '₦' + (Math.abs(k) / 100).toLocaleString('en-NG', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function totals() {
    var done = 0, total = 0;
    rows.forEach(function (row) {
      var raw = row.querySelector('input').value.replace(/[,\s]/g, ''), counted = parseFloat(raw);
      var kept = row.dataset.draft !== '' && counted === Number(row.dataset.draft);
      var recorded = Number(kept ? row.dataset.recorded : row.dataset.now);
      row.querySelector('[data-recorded-cell]').textContent = recorded;
      if (raw === '' || isNaN(counted)) {
        row.querySelector('[data-variance]').textContent = row.querySelector('[data-value]').textContent = '—';
        return;
      }
      var variance = Math.round((counted - recorded) * 1000) / 1000, value = Math.round(variance * Number(row.dataset.cost));
      done++; total += value;
      row.querySelector('[data-variance]').textContent = (variance > 0 ? '+' : '') + variance;
      row.querySelector('[data-value]').textContent = money(value);
    });
    document.getElementById('counted-of').textContent = done + ' of ' + rows.length + ' counted';
    document.getElementById('total-value').textContent = money(total);
  }
  document.getElementById('count-form').addEventListener('input', totals);
  document.getElementById('find').addEventListener('input', function () {
    var term = this.value.trim().toLowerCase();
    rows.forEach(function (row) { row.hidden = term !== '' && row.dataset.name.indexOf(term) === -1; });
  });
  // Enter in a count box moves to the next one instead of saving a half-finished count.
  document.getElementById('count-form').addEventListener('keydown', function (e) {
    if (e.key !== 'Enter' || e.target.tagName !== 'INPUT') return;
    e.preventDefault();
    var boxes = Array.prototype.slice.call(this.querySelectorAll('[data-row]:not([hidden]) input:not([disabled])'));
    var next = boxes[boxes.indexOf(e.target) + 1];
    if (next) next.focus();
  });
  totals();
})();
</script>
@endsection
