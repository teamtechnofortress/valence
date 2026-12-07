@extends('layouts.app')
@section('title', 'Suppliers')
@section('content')
<div class="page-head"><h1>Suppliers</h1>
  @can('suppliers.create')<a class="btn primary" href="{{ route('suppliers.create') }}">Add Supplier</a>@endcan</div>

<form class="card filters" method="GET" action="{{ route('suppliers.index') }}">
  <div style="flex:1;min-width:220px"><label for="f-q">Search</label>
    <input type="text" id="f-q" name="q" value="{{ $q }}" placeholder="Name, contact person, phone or email"></div>
  <button class="btn">Search</button>
  @if($q !== '')<a class="btn" href="{{ route('suppliers.index') }}">Reset</a>@endif
</form>

<div class="card table-scroll">
  <table>
    <thead><tr><th>Name</th><th>Contact person</th><th>Phone</th><th>Email</th><th>Address</th><th></th></tr></thead>
    <tbody>
    @forelse($suppliers as $supplier)
      <tr>
        <td><a href="{{ route('suppliers.show', $supplier) }}"><b>{{ $supplier->name }}</b></a></td>
        <td>{{ $supplier->contact_person ?: '—' }}</td>
        <td style="white-space:nowrap">{{ $supplier->phone ?: '—' }}</td>
        <td>{{ $supplier->email ?: '—' }}</td>
        <td>{{ $supplier->address ?: '—' }}</td>
        <td class="right">@can('suppliers.edit')<a class="btn sm" href="{{ route('suppliers.edit', $supplier) }}">Edit</a>@endcan</td>
      </tr>
    @empty
      <tr><td colspan="6" class="muted" style="text-align:center;padding:24px">
        @if($q !== '') No suppliers match “{{ $q }}”. @else No suppliers yet. @can('suppliers.create')<a href="{{ route('suppliers.create') }}">Add your first supplier</a>.@endcan @endif</td></tr>
    @endforelse
    </tbody>
  </table>
  @if($suppliers->hasPages())
  <div class="pager">
    <span class="muted small">{{ $suppliers->firstItem() }}–{{ $suppliers->lastItem() }} of {{ $suppliers->total() }}</span>
    @if($suppliers->previousPageUrl())<a class="btn sm" href="{{ $suppliers->previousPageUrl() }}">Previous</a>@endif
    @if($suppliers->nextPageUrl())<a class="btn sm" href="{{ $suppliers->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
</div>
@endsection
