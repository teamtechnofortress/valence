@extends('layouts.app')
@section('title', 'Held Loads (Unstocked)')
@section('content')
@php $qty = fn ($q) => rtrim(rtrim(number_format((float) $q, 3, '.', ''), '0'), '.'); @endphp
<div class="page-head">
  <h1>Held Loads (Unstocked)</h1>
  <a class="btn" href="{{ route('sales.returns') }}">Back to Returns</a>
</div>
<p class="muted">Unsold drinks kept aside for a salesman. They are not in stock, and their value is still on what he owes. Put them back in stock, or mark them sold when he sells them.</p>

@forelse($groups as $name => $loads)
  <div class="card" style="overflow-x:auto">
    <h2>{{ $name }} <span class="muted small">— {{ money($loads->sum(fn ($l) => $l->remainingValue())) }} held</span></h2>
    <table>
      <thead><tr><th>Held since</th><th>Sale</th><th>Item</th><th>Held</th><th>Value</th><th style="width:110px">How many</th><th></th></tr></thead>
      <tbody>
      @foreach($loads as $load)
        <tr>
          <td>{{ fmt_datetime($load->held_at) }}</td>
          <td>{{ $load->sale?->number }}</td>
          <td>{{ $load->name }}</td>
          <td>{{ $load->remaining() }}</td>
          <td>{{ money($load->remainingValue()) }}</td>
          @can('returns.create')
          <td colspan="2">
            <form method="POST" action="{{ route('sales.returns.held.release', $load) }}" class="inline-form" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
              @csrf
              <input type="hidden" name="token" value="{{ \Illuminate\Support\Str::uuid() }}">
              <input type="text" name="qty" inputmode="decimal" value="{{ $load->remaining() }}" aria-label="How many of {{ $load->name }}" style="width:80px">
              <button class="btn sm" name="action" value="stock" onclick="return confirm('Put these back in stock? His debt is reduced, or the money goes to his wallet if it was paid.')">Return to Stock</button>
              <button class="btn sm" name="action" value="sold" onclick="return confirm('Mark these as sold? The debt stays until he pays it.')">Sold</button>
            </form>
          </td>
          @else
          <td colspan="2"></td>
          @endcan
        </tr>
      @endforeach
      </tbody>
    </table>
  </div>
@empty
  <div class="card muted" style="text-align:center;padding:24px">Nothing is being held for anyone.</div>
@endforelse
@endsection
