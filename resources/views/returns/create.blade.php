@extends('layouts.app')
@section('title', 'New Return / Cancellation')
@section('content')
@php $qty = fn ($q) => rtrim(rtrim(number_format((float) $q, 3, '.', ''), '0'), '.'); @endphp
<div class="page-head">
  <h1>New Return / Cancellation</h1>
  <a class="btn" href="{{ $sale ? route('sales.returns.create') : route('sales.returns') }}">{{ $sale ? 'Pick another sale' : 'Back to Returns' }}</a>
</div>

@if(! $sale)
  <form class="card filters" method="GET" action="{{ route('sales.returns.create') }}">
    <div style="flex:1"><label for="q">Find the original sale</label>
      <input type="text" id="q" name="q" value="{{ $term }}" placeholder="Sale number, customer name or phone"></div>
    <button class="btn">Search</button>
  </form>
  <div class="card" style="overflow-x:auto">
    <table>
      <thead><tr><th>Date</th><th>Sale</th><th>Customer / Salesman</th><th>Total</th><th>Owing</th><th></th></tr></thead>
      <tbody>
      @forelse($sales as $row)
        <tr>
          <td>{{ fmt_datetime($row->sold_at) }}</td>
          <td>{{ $row->number }}</td>
          <td>{{ $row->customer?->name ?? 'Walk-in Customer' }}</td>
          <td>{{ money($row->netTotal()) }}</td>
          <td>{{ $row->credit?->outstanding() > 0 ? money($row->credit->outstanding()) : '—' }}</td>
          <td class="right"><a class="btn sm" href="{{ route('sales.returns.create', ['sale' => $row->id]) }}">Select</a></td>
        </tr>
      @empty
        <tr><td colspan="6" class="muted" style="text-align:center;padding:24px">No sale found.</td></tr>
      @endforelse
      </tbody>
    </table>
    <p class="muted small">The 20 latest matching sales are shown.</p>
  </div>
@elseif($sale->status !== 'completed' || $sale->source === 'import')
  <div class="card">Nothing can be returned on {{ $sale->number }}.</div>
@else
  <div class="card">
    <div class="grid g3">
      <div><div class="stat-label">{{ $sale->number }}</div>{{ fmt_datetime($sale->sold_at) }}</div>
      <div><div class="stat-label">{{ $sale->customer?->isSalesman() ? 'Salesman' : 'Customer' }}</div>{{ $sale->customer?->name ?? 'Walk-in Customer' }}</div>
      <div><div class="stat-label">Total / Owing</div>{{ money($sale->netTotal()) }} / {{ money($sale->credit?->outstanding() ?? 0) }}</div>
    </div>
  </div>

  <form class="card" method="GET" action="{{ route('sales.returns.create') }}" id="return-form">
    <input type="hidden" name="sale" value="{{ $sale->id }}">
    <input type="hidden" name="preview" value="1">
    <table>
      <thead><tr><th>Item</th><th>Sold</th><th>Already returned</th><th style="width:160px">Quantity now</th></tr></thead>
      <tbody>
      @foreach($sale->items as $item)
        @php $left = (float) $item->quantity - (float) $item->returned_quantity - (float) $sale->heldLoads->where('sale_item_id', $item->id)->sum(fn ($h) => $h->remainingMilli() / 1000); @endphp
        <tr>
          <td>{{ $item->name }}</td>
          <td>{{ $qty($item->quantity) }}{{ $item->bulk_unit ? ' '.$item->bulk_unit.' of '.$item->units_per_bulk : '' }}</td>
          <td>{{ $qty($item->returned_quantity) }}@if($sale->heldLoads->where('sale_item_id', $item->id)->sum(fn ($h) => $h->remainingMilli()) > 0) <span class="muted small">({{ $qty($sale->heldLoads->where('sale_item_id', $item->id)->sum(fn ($h) => $h->remainingMilli()) / 1000) }} held)</span>@endif @if($item->swapped_quantity > 0) <span class="muted small">({{ $qty($item->swapped_quantity) }} swapped)</span>@endif</td>
          <td><input type="text" name="qty[{{ $item->id }}]" inputmode="decimal" aria-label="Quantity of {{ $item->name }}" data-left="{{ $qty($left) }}"
                value="{{ is_scalar($input['qty'][$item->id] ?? '') ? ($input['qty'][$item->id] ?? '') : '' }}" placeholder="0" @disabled($left <= 0)></td>
        </tr>
      @endforeach
      </tbody>
    </table>
    <button type="button" class="btn sm" id="all-items">Everything (cancel the order)</button>

    <label for="action">What happens to the drinks?</label>
    <select id="action" name="action">
      <option value="stock" @selected($input['action'] === 'stock')>Return to stock</option>
      <option value="hold" @selected($input['action'] === 'hold')>Hold for the salesman (unstocked)</option>
    </select>
    <div class="help">Hold keeps the drinks aside for him: stock does not change and their value stays on what he owes.</div>

    <div class="grid-2">
      <div><label for="reason">Reason <span class="req">*</span></label>
        <select id="reason" name="reason"><option value="">Choose…</option>
          @foreach(\App\Models\SaleReturn::REASONS as $key => $label)<option value="{{ $key }}" @selected($input['reason'] === $key)>{{ $label }}</option>@endforeach
        </select>
        <div class="help">Damaged drinks are swapped for the same drink. The sale amount does not change.</div></div>
      <div><label for="method">If money is owed back</label>
        <select id="method" name="method">
          @foreach($methods as $m)<option value="{{ $m }}" @selected($input['method'] === $m)>{{ $m === \App\Services\Checkout::STORE_CREDIT ? 'Store Credit (credit to account)' : $m }}</option>@endforeach
        </select>
        <div class="help">Only used when the drinks were already paid for. Owner only.</div></div>
    </div>
    <label for="note">Note</label>
    <input type="text" id="note" name="note" maxlength="500" value="{{ $input['note'] }}">
    <div class="actions"><button class="btn primary">Check what happens</button></div>
  </form>

  @if($problem)<div class="banner error" role="alert">{{ $problem }}</div>@endif

  @if($plan && ($plan['hold'] ?? false))
    <form class="card" method="POST" action="{{ route('sales.returns.store') }}" id="confirm-form">
      @csrf
      <h2>Hold for the salesman</h2>
      <ul>
        @foreach($plan['lines'] as $line)
          <li>{{ $line['quantity'] }} × {{ $line['item']->name }} — kept aside for him, not added to stock</li>
        @endforeach
      </ul>
      <table class="mini" style="max-width:420px">
        <tr><td>Value of these drinks</td><td class="right"><b>{{ money($plan['value']) }}</b></td></tr>
        <tr><td>Stock</td><td class="right">Unchanged</td></tr>
        <tr><td>His debt</td><td class="right">Unchanged (still includes these drinks)</td></tr>
      </table>
      <input type="hidden" name="sale" value="{{ $sale->id }}">
      <input type="hidden" name="token" value="{{ $token }}">
      <input type="hidden" name="action" value="hold">
      @foreach($plan['lines'] as $id => $line)<input type="hidden" name="qty[{{ $id }}]" value="{{ $line['quantity'] }}">@endforeach
      <label class="inline"><input type="checkbox" name="confirm" value="1" required> I confirm these drinks are kept aside for him.</label>
      <button class="btn primary">Confirm</button>
    </form>
  @elseif($plan)
    <form class="card" method="POST" action="{{ route('sales.returns.store') }}" id="confirm-form">
      @csrf
      <h2>{{ $plan['swap'] ? 'Damaged swap' : ($plan['status'] === 'cancelled' ? 'Cancel the order' : 'Return') }}</h2>
      <ul>
        @foreach($plan['lines'] as $line)
          <li>{{ $line['quantity'] }} × {{ $line['item']->name }} — {{ $plan['swap'] ? 'damaged; give the same quantity of good stock' : ($line['item']->product_id ? 'goes back into stock' : 'service, no stock') }}</li>
        @endforeach
      </ul>
      <table class="mini" style="max-width:420px">
        @if($plan['swap'])
          <tr><td>Sale amount</td><td class="right">Unchanged</td></tr>
        @else
          <tr><td>Taken off the sale</td><td class="right"><b>{{ money($plan['value']) }}</b></td></tr>
          <tr><td>Taken off the debt</td><td class="right">{{ money($plan['debt']) }}</td></tr>
          @if($plan['money'])<tr><td>Money back by {{ $plan['method'] }}</td><td class="right"><b>{{ money($plan['money']) }}</b></td></tr>@endif
          @if($plan['credit'])<tr><td>Added to store credit</td><td class="right"><b>{{ money($plan['credit']) }}</b></td></tr>@endif
        @endif
      </table>
      <input type="hidden" name="sale" value="{{ $sale->id }}">
      <input type="hidden" name="token" value="{{ $token }}">
      <input type="hidden" name="reason" value="{{ $input['reason'] }}">
      <input type="hidden" name="method" value="{{ $input['method'] }}">
      <input type="hidden" name="note" value="{{ $input['note'] }}">
      @foreach($plan['lines'] as $id => $line)<input type="hidden" name="qty[{{ $id }}]" value="{{ $line['quantity'] }}">@endforeach
      <label class="inline"><input type="checkbox" name="confirm" value="1" required> I confirm this. It cannot be undone.</label>
      <button class="btn danger">Confirm</button>
    </form>
  @endif

  <script>
    (function () {
      var action = document.getElementById('action'), reason = document.getElementById('reason');
      function sync() { reason.required = action.value !== 'hold'; reason.closest('div').style.opacity = action.value === 'hold' ? '.5' : ''; }
      action.addEventListener('change', sync); sync();
    })();
    document.getElementById('all-items').addEventListener('click', function () {
      document.querySelectorAll('#return-form [data-left]').forEach(function (i) { if (!i.disabled) i.value = i.dataset.left; });
    });
  </script>
@endif
@endsection
