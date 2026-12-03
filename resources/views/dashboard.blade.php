@extends('layouts.app')
@section('title', 'Dashboard')
@section('content')
@if($profileIncomplete)
  <div class="banner info">Complete your business profile — add your street, city and state.
    @can('settings.edit')<a href="{{ route('settings.show','business') }}"><b>Open Business Details →</b></a>@endcan</div>
@endif
<div class="card"><h2>Welcome back, {{ $user->name }}!</h2>
  <p class="muted">You are signed in as <b>{{ $user->role->name }}</b> at <b>{{ $store?->name }}</b>. Sales, stock and report figures arrive with their phases.</p></div>
<div class="grid g2">
  <div class="card"><h2>Business summary</h2>
    <table><tbody>
      <tr><td class="muted">Business</td><td>{{ $business->name }} <span class="muted small">({{ $business->code }})</span></td></tr>
      <tr><td class="muted">Type</td><td>{{ $business->type }}</td></tr>
      <tr><td class="muted">Status</td><td><span class="badge ok">{{ $business->status }}</span></td></tr>
      <tr><td class="muted">Store</td><td>{{ $store?->name }}</td></tr>
      <tr><td class="muted">Team members</td><td>{{ $memberCount }}</td></tr>
    </tbody></table></div>
  <div class="card"><h2>What your role can do</h2>
    <p><span class="stat">{{ $permissionCount }}</span> <span class="muted">permissions</span></p>
    <p class="muted small">Role: <b>{{ $user->role->name }}</b></p>
    <div>@foreach(config('navigation') as $sec)@foreach($sec['items'] as $it)
      @if(!$it['permission'] || $user->hasPermission($it['permission']))<span class="badge ok" style="margin:2px">{{ $it['label'] }}</span>@endif
    @endforeach @endforeach</div>
    <p class="help">Anything not listed is blocked on the server for this role, not just hidden from the menu.</p></div>
</div>
@endsection
