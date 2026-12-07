@extends('layouts.app')
@section('title', $supplier->name)
@section('content')
<div class="page-head"><h1>{{ $supplier->name }}</h1>
  <div class="head-actions">
    <a class="btn" href="{{ route('suppliers.index') }}">Back</a>
    @can('suppliers.edit')<a class="btn primary" href="{{ route('suppliers.edit', $supplier) }}">Edit</a>@endcan
  </div></div>
<div class="card" style="max-width:620px"><table><tbody>
  <tr><td class="muted">Contact person</td><td>{{ $supplier->contact_person ?: '—' }}</td></tr>
  <tr><td class="muted">Phone</td><td>@if($supplier->phone)<a href="tel:{{ $supplier->phone }}">{{ $supplier->phone }}</a>@else — @endif</td></tr>
  <tr><td class="muted">Email</td><td>@if($supplier->email)<a href="mailto:{{ $supplier->email }}">{{ $supplier->email }}</a>@else — @endif</td></tr>
  <tr><td class="muted">Address</td><td>{{ $supplier->address ?: '—' }}</td></tr>
  <tr><td class="muted">Notes</td><td style="white-space:pre-line">{{ $supplier->notes ?: '—' }}</td></tr>
</tbody></table></div>
@can('suppliers.delete')
<form method="POST" action="{{ route('suppliers.destroy', $supplier) }}" onsubmit="return confirm('Remove this supplier from the list?')">@csrf @method('DELETE')<button class="btn danger">Remove Supplier</button></form>
@endcan
@endsection
