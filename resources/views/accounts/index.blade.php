@extends('layouts.app')
@section('title', 'Salesman Accounts')
@section('content')
<div class="page-head">
  <h1>Salesman Accounts</h1>
  <form method="GET" class="head-actions"><input type="date" name="date" value="{{ $date }}" aria-label="Day" onchange="this.form.submit()"></form>
</div>
<div class="card table-scroll">
  <table>
    <thead><tr><th>Salesman</th><th class="right">Still to deliver</th><th class="right">Delivered</th><th class="right">Sent back</th><th class="right">Money received</th><th class="right">Unpaid on them now</th></tr></thead>
    <tbody>
    @forelse($rows as $r)
      <tr><td><a href="{{ route('accounts.show', ['driver' => $r['driver'], 'date' => $date]) }}"><b>{{ $r['driver']->name }}</b></a><div class="muted small">{{ $r['driver']->vehicle }}</div></td>
        <td class="right">{{ $r['waiting'] }}</td>
        <td class="right">{{ money($r['supplied']) }}</td>
        <td class="right">{{ money($r['returned']) }}</td>
        <td class="right">{{ money($r['received']) }}<div class="muted small">{{ $r['methods']->map(fn ($sum, $method) => $method.' '.money($sum))->implode(' · ') }}</div></td>
        <td class="right"><b>{{ money($r['owed']) }}</b></td></tr>
    @empty
      <tr><td colspan="6" class="muted">No salesmen yet. Add them under Settings, Drivers.</td></tr>
    @endforelse
    </tbody>
  </table>
</div>
<p class="help">Delivered, sent back and money received are for the chosen day. Unpaid is what is still outstanding today.</p>
@endsection
