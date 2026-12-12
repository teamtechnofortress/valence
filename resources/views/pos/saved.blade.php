@extends('layouts.app')
@section('title', 'Saved Sales')
@section('content')
<div class="page-head"><h1>Saved Sales</h1></div>
@if($codes)
<form class="card filters" method="GET" action="{{ route('sales.waiting') }}">
  <input type="text" name="code" placeholder="Code, e.g. PS-7K2QM" aria-label="Saved sale code" autocomplete="off" required>
  <button class="btn primary">Open code</button>
</form>
@endif
<div class="card table-scroll">
  <table>
    <thead><tr>@if($codes)<th>Code</th>@endif<th>Saved</th><th>Saved by</th><th>Salesman</th><th class="right">Total items</th><th class="right">Total</th><th></th></tr></thead>
    <tbody>
    @forelse($sales as $sale)
      <tr>
        @if($codes)<td><b>{{ $sale->code }}</b></td>@endif
        <td>{{ fmt_datetime($sale->updated_at) }}</td>
        <td>{{ $sale->user->name }}</td>
        <td>{{ $sale->customer?->name ?? 'Walk-in Customer' }}</td>
        <td class="right">{{ $sale->itemCount() }}</td>
        <td class="right"><b>{{ money($sale->total) }}</b></td>
        <td class="right" style="white-space:nowrap">
          <a class="btn sm primary" href="{{ route('sales.waiting.open', $sale->id) }}">View &amp; Complete</a>
          @if(app(\App\Services\Settings::class)->get(auth()->user()->business_id, 'dockets_enabled'))<a class="btn sm" href="{{ route('sales.saved.docket', $sale->id) }}">Docket</a>@endif
          @if(auth()->user()->isOwner())
          <form method="POST" action="{{ route('sales.saved.destroy', $sale->id) }}" style="display:inline" onsubmit="return confirm('Delete this saved sale for good?')">@csrf @method('DELETE')<button class="btn sm danger">Delete</button></form>
          @endif
        </td>
      </tr>
    @empty
      <tr><td colspan="7" class="muted" style="text-align:center;padding:24px">No saved sales are waiting.</td></tr>
    @endforelse
    </tbody>
  </table>
</div>
@endsection
