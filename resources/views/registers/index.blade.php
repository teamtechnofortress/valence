@extends('layouts.app')
@section('title', 'Cash Register')
@section('content')
<div class="page-head">
  <h1>Cash Register</h1>
  @if($enabled && $register && $register->opening_float !== null)
    @can('registers.manage')<a class="btn primary" href="{{ route('registers.close', $register) }}">Close Register</a>@endcan
  @endif
</div>
@include('registers._tabs')

@if(! $enabled)
  <div class="banner info">The cash register is switched off. Sales are not being recorded in it.
    @can('settings.edit')<a href="{{ route('settings.show', 'sales') }}"><b>Open Settings →</b></a>@endcan</div>
@elseif(! $register)
  <div class="card" style="max-width:520px">
    <h2>The register is closed</h2>
    @if($last)
      <p>It will open with <b>{{ money($last->counted) }}</b>, the cash counted at the last close on {{ fmt_datetime($last->closed_at) }}.</p>
    @else
      <p class="muted">First day: count the cash you are starting with and enter it. From then on it carries over by itself.</p>
    @endif
    @can('registers.manage')
      <form method="POST" action="{{ route('registers.open') }}">@csrf
        @unless($last)
          <label for="opening_float">Opening float (₦) <span class="req">*</span></label>
          <input type="text" inputmode="decimal" id="opening_float" name="opening_float" value="{{ old('opening_float') }}" required autocomplete="off">
        @endunless
        <div class="actions"><button class="btn primary">Open Register</button></div>
      </form>
      <p class="help">A sale made while it is closed opens it automatically.</p>
    @endcan
  </div>
@else
  @if($stale)
    <div class="banner upgrade">This register was opened on {{ fmt_date($register->opened_at) }} and has not been closed. Close it so today starts from a fresh count.</div>
  @endif

  <div class="card">
    <span class="badge ok">Open</span>
    <span class="muted">Opened {{ fmt_datetime($register->opened_at) }} by {{ $register->openedBy->name }}</span>
    @if($register->opening_float !== null)<span style="margin-left:12px">Opening float <b>{{ money($register->opening_float) }}</b></span>@endif
  </div>

  @if($register->opening_float === null)
    <div class="card" style="max-width:520px">
      <h2>Enter the opening float</h2>
      <p class="muted">First day only: the cash that was in the register before the first sale. It cannot be changed afterwards.</p>
      @can('registers.manage')
        <form method="POST" action="{{ route('registers.float', $register) }}">@csrf
          <label for="opening_float">Opening float (₦) <span class="req">*</span></label>
          <input type="text" inputmode="decimal" id="opening_float" name="opening_float" required autocomplete="off">
          <div class="actions"><button class="btn primary">Save Float</button></div>
        </form>
      @endcan
    </div>
  @endif

  @if($summary)
    @include('registers._breakdown')
  @else
    <div class="banner info">Expected cash is shown after you close the register and enter what you counted.</div>
  @endif

  @can('registers.manage')
  <form class="card filters" method="POST" action="{{ route('registers.cash', $register) }}">@csrf
    <div><label for="c-type">Cash movement</label>
      <select id="c-type" name="type">
        <option value="paid_in">Cash paid in</option>
        <option value="paid_out" @selected(old('type') === 'paid_out')>Cash paid out</option>
      </select></div>
    <div><label for="c-amount">Amount (₦)</label><input type="text" inputmode="decimal" id="c-amount" name="amount" value="{{ old('amount') }}" required autocomplete="off"></div>
    <div style="flex:1;min-width:200px"><label for="c-note">What for</label><input type="text" id="c-note" name="note" value="{{ old('note') }}" maxlength="200" required></div>
    <button class="btn">Record</button>
  </form>
  @endcan

  @include('registers._transactions')
@endif
@endsection
