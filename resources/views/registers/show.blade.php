@extends('layouts.app')
@section('title', 'Register Report')
@section('content')
@php [$tone, $word] = $register->varianceBadge(); @endphp
<div class="page-head"><h1>Register Report</h1><a class="btn" href="{{ route('registers.index') }}">Current Register</a></div>
@include('registers._tabs')
<div class="card">
  <span class="badge off">Closed</span>
  <span class="muted">{{ $register->store?->name }} · opened {{ fmt_datetime($register->opened_at) }} by {{ $register->openedBy->name }} · closed {{ fmt_datetime($register->closed_at) }} by {{ $register->closedBy->name }}</span>
</div>
<div class="grid g3">
  <div class="card"><div class="stat-label">Expected</div><div class="stat">{{ money($register->expected) }}</div></div>
  <div class="card"><div class="stat-label">Counted</div><div class="stat">{{ money($register->counted) }}</div><div class="small muted">Next opening float</div></div>
  <div class="card"><div class="stat-label">Variance</div><div class="stat">{{ money($register->variance) }}</div><span class="badge {{ $tone }}">{{ $word }}</span></div>
</div>
@include('registers._breakdown')
@include('registers._transactions', ['entries' => $summary['entries']])
@endsection
