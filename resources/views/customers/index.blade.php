@extends('layouts.app')
@php
  $one = \App\Models\Customer::TYPES[$type];
  $many = $type === 'customer' ? 'Customers' : 'Salesmen';
  $add = route('customers.create', $type === 'customer' ? ['type' => 'customer'] : []);
  $all = route('customers.index', $type === 'customer' ? ['tab' => 'customers'] : []);
@endphp
@section('title', $many)
@section('content')
@php $filtered = $q !== '' || $status || request()->filled('group'); @endphp
<div class="page-head"><h1>{{ $many }}</h1>
  @can('customers.create')<a class="btn primary" href="{{ $add }}">Add {{ $one }}</a>@endcan</div>
@include('customers._tabs')

<div class="grid {{ $showCredit ? 'g4' : 'g2' }}">
  <div class="card"><div class="stat-label">Total {{ strtolower($many) }}</div><div class="stat" data-figure="total">{{ number_format($stats['total']) }}</div></div>
  <div class="card"><div class="stat-label">Active</div><div class="stat" data-figure="active">{{ number_format($stats['active']) }}</div></div>
  @if($showCredit)
    <div class="card"><div class="stat-label">With credit</div><div class="stat" data-figure="with-credit">{{ number_format($stats['withCredit']) }}</div></div>
    <div class="card"><div class="stat-label">Outstanding credit</div><div class="stat" data-figure="outstanding">{{ money($stats['outstanding']) }}</div></div>
  @endif
</div>

<form class="card filters" method="GET" action="{{ route('customers.index') }}">
  @if($type === 'customer')<input type="hidden" name="tab" value="customers">@endif
  <div style="flex:1;min-width:220px"><label for="f-q">Search</label>
    <input type="text" id="f-q" name="q" value="{{ $q }}" placeholder="Name, phone, email or ID"></div>
  <div><label for="f-status">Status</label><select id="f-status" name="status"><option value="">All</option>
    @foreach($statuses as $key => $label)<option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>@endforeach
  </select></div>
  <div><label for="f-group">Group</label><select id="f-group" name="group"><option value="">All</option>
    @foreach($groups as $group)<option value="{{ $group->id }}" @selected(request('group') == $group->id)>{{ $group->name }}</option>@endforeach
  </select></div>
  <button class="btn">Filter</button>
  @if($filtered)<a class="btn" href="{{ $all }}">Reset</a>@endif
</form>

<div class="card table-scroll">
  <table>
    <thead><tr><th>{{ $one }} ID</th><th>Name</th><th>Phone</th><th>Group</th>
      @foreach($listFields as $field)<th>{{ $field->label }}</th>@endforeach
      <th>Status</th>@if($showCredit)<th class="right">Owes</th>@endif<th></th></tr></thead>
    <tbody>
    @forelse($customers as $customer)
      <tr>
        <td class="small">{{ $customer->code }}</td>
        <td><a href="{{ route('customers.show', $customer) }}"><b>{{ $customer->name }}</b></a>
          <div class="muted small">{{ $customer->email }}</div></td>
        <td>{{ $customer->phone ?? '—' }}</td>
        <td>{{ $customer->group?->name ?? '—' }}</td>
        @foreach($listFields as $field)<td>{{ $field->display($customer->custom[$field->id] ?? null) }}</td>@endforeach
        <td>@include('customers._status', ['owes' => $showCredit && $customer->outstanding > 0])</td>
        @if($showCredit)<td class="right">{{ money($customer->outstanding ?? 0) }}</td>@endif
        <td class="right">@can('customers.edit')<a class="btn sm" href="{{ route('customers.edit', $customer) }}">Edit</a>@endcan</td>
      </tr>
    @empty
      <tr><td colspan="{{ 7 + $listFields->count() }}" class="muted" style="text-align:center;padding:24px">
        @if($filtered) No {{ strtolower($many) }} match these filters. @else No {{ strtolower($many) }} yet. @can('customers.create')<a href="{{ $add }}">Add your first {{ strtolower($one) }}</a>.@endcan @endif</td></tr>
    @endforelse
    </tbody>
  </table>
  @if($customers->hasPages())
  <div class="pager">
    <span class="muted small">{{ $customers->firstItem() }}–{{ $customers->lastItem() }} of {{ $customers->total() }}</span>
    @if($customers->previousPageUrl())<a class="btn sm" href="{{ $customers->previousPageUrl() }}">Previous</a>@endif
    @if($customers->nextPageUrl())<a class="btn sm" href="{{ $customers->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
</div>

@if($type === 'salesman' && auth()->user()->hasPermission('customers.create'))
<div class="card" style="max-width:620px">
  <h2>Import from Excel</h2>
  <p class="muted">Only <b>Name</b> is required. A row whose phone (or, with no phone, name) is already on file is skipped. New group names are created.
    <a href="{{ route('customers.import.template') }}">Download the template</a>.</p>
  <form method="POST" action="{{ route('customers.import') }}" enctype="multipart/form-data">@csrf
    <input type="file" name="file" accept=".xlsx,.csv" required>
    <div class="actions"><button class="btn">Import Excel</button></div>
  </form>
</div>
@endif
@endsection
