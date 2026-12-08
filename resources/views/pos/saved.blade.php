@extends('layouts.app')
@section('title', 'Saved Sales')
@section('content')
<div class="page-head"><h1>Saved Sales</h1></div>
<div class="card table-scroll">
  <table>
    <thead><tr><th>Saved</th><th>Saved by</th><th>Salesman</th><th class="right">Total items</th><th class="right">Total</th><th></th></tr></thead>
    <tbody>
    @forelse($sales as $sale)
      <tr>
        <td>{{ fmt_datetime($sale->updated_at) }}</td>
        <td>{{ $sale->user->name }}</td>
        <td>{{ $sale->customer?->name ?? 'Walk-in Customer' }}</td>
        <td class="right">{{ $sale->itemCount() }}</td>
        <td class="right"><b>{{ money($sale->total) }}</b></td>
        <td class="right" style="white-space:nowrap">
          <a class="btn sm primary" href="{{ route('sales.waiting.open', $sale->id) }}">View &amp; Complete</a>
          @if(auth()->user()->isOwner())
          <form method="POST" action="{{ route('sales.saved.destroy', $sale->id) }}" style="display:inline" onsubmit="return confirm('Delete this saved sale for good?')">@csrf @method('DELETE')<button class="btn sm danger">Delete</button></form>
          @endif
        </td>
      </tr>
    @empty
      <tr><td colspan="6" class="muted" style="text-align:center;padding:24px">No saved sales are waiting.</td></tr>
    @endforelse
    </tbody>
  </table>
</div>
@endsection
