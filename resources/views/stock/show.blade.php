@extends('layouts.app')
@section('title', $count->number)
@section('content')
@php
  [$tone, $word] = $count->badge();
  $trim = fn ($q) => rtrim(rtrim(number_format((float) $q, 3, '.', ''), '0'), '.') ?: '0';
  $signed = fn ($q) => ((float) $q > 0 ? '+' : '').$trim($q);
  $pending = $count->status === 'pending';
  $moved = $pending && $count->items->contains(fn ($i) => abs($now[$i->id] - (float) $i->recorded) > 0.0005);
@endphp
<div class="page-head"><h1>{{ $count->number }} <span class="badge {{ $tone }}">{{ $word }}</span></h1>
  <a class="btn" href="{{ route('stock.adjustments', ['status' => $count->status]) }}">Back</a></div>

@if($pending)<div class="banner info">Stock has not changed. It changes only if this is approved.</div>@endif
@if($moved)<div class="banner error">Stock has moved since this was counted. Approving adds the difference that was found to what is there now — check that the last column makes sense, or reject and count again.</div>@endif

<div class="card" style="max-width:620px"><table><tbody>
  <tr><td class="muted">Counted by</td><td>{{ $count->counter->name }}</td></tr>
  <tr><td class="muted">Counted on</td><td>{{ fmt_datetime($count->counted_at) }}</td></tr>
  @unless($pending)
    <tr><td class="muted">{{ $count->status === 'rejected' ? 'Rejected by' : 'Approved by' }}</td><td>{{ $count->auto_approved ? 'Automatic (below the limit in Settings)' : $count->decider?->name }}</td></tr>
    <tr><td class="muted">Decided on</td><td>{{ fmt_datetime($count->decided_at) }}</td></tr>
  @endunless
  @if($count->note)<tr><td class="muted">Note</td><td>{{ $count->note }}</td></tr>@endif
  @if($count->decision_note)<tr><td class="muted">Reason given</td><td>{{ $count->decision_note }}</td></tr>@endif
</tbody></table></div>

<div class="card table-scroll">
  <table>
    <thead><tr><th>Product</th><th class="right">Recorded</th><th class="right">Counted</th><th class="right">Variance</th><th class="right">Value</th>
      @if($pending)<th class="right">In stock now</th><th class="right">After approval</th>@endif</tr></thead>
    <tbody>
    @foreach($count->items as $item)
      <tr>
        <td>{{ $item->name }}<div class="small muted">{{ $item->unit }}</div></td>
        <td class="right">{{ $trim($item->recorded) }}</td>
        <td class="right">{{ $trim($item->counted) }}</td>
        <td class="right" data-figure="variance">{{ $signed($item->variance) }}</td>
        <td class="right">{{ money($item->value) }}</td>
        @if($pending)<td class="right">{{ $trim($now[$item->id]) }}</td><td class="right"><b data-figure="after">{{ $trim($now[$item->id] + (float) $item->variance) }}</b></td>@endif
      </tr>
    @endforeach
    </tbody>
    <tfoot><tr><th colspan="4">{{ $count->items->count() }} product(s) counted</th><th class="right" data-figure="total">{{ money($count->variance_value) }}</th>@if($pending)<th colspan="2"></th>@endif</tr></tfoot>
  </table>
  <p class="help">Value is the variance at cost. Below zero means drinks are missing.</p>
</div>

@if($pending && auth()->user()->hasPermission('stock_adjustments.approve'))
<div class="card" style="max-width:620px">
  <h2>Decide</h2>
  <form method="POST" action="{{ route('stock.adjustments.approve', $count) }}" onsubmit="return confirm('Approve {{ $count->number }} and change stock?')">@csrf
    <button class="btn primary">Approve and update stock</button></form>
  <form method="POST" action="{{ route('stock.adjustments.reject', $count) }}">@csrf
    <label for="why">Reason for rejecting (optional)</label><input type="text" id="why" name="why" maxlength="500">
    <div class="actions"><button class="btn danger">Reject — keep stock as it is</button></div></form>
</div>
@endif
@endsection
