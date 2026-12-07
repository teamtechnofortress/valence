@extends('layouts.app')
@section('title', $supplier->exists ? 'Edit '.$supplier->name : 'Add Supplier')
@section('content')
@php $back = $supplier->exists ? route('suppliers.show', $supplier) : route('suppliers.index'); @endphp
<div class="page-head"><h1>{{ $supplier->exists ? 'Edit '.$supplier->name : 'Add Supplier' }}</h1><a class="btn" href="{{ $back }}">Back</a></div>
<form class="card" style="max-width:620px" method="POST" action="{{ $supplier->exists ? route('suppliers.update', $supplier) : route('suppliers.store') }}">
  @csrf @if($supplier->exists) @method('PUT') @endif
  <label for="name">Name <span class="req">*</span></label><input type="text" id="name" name="name" value="{{ old('name', $supplier->name) }}" maxlength="150" required placeholder="e.g. company or distributor name">
  <label for="contact_person">Contact person</label><input type="text" id="contact_person" name="contact_person" value="{{ old('contact_person', $supplier->contact_person) }}" maxlength="150">
  <div class="grid-2">
    <div><label for="phone">Phone</label><input type="text" id="phone" name="phone" value="{{ old('phone', $supplier->phone) }}" placeholder="0803 123 4567"></div>
    <div><label for="email">Email</label><input type="email" id="email" name="email" value="{{ old('email', $supplier->email) }}" maxlength="150"></div>
  </div>
  <label for="address">Address</label><input type="text" id="address" name="address" value="{{ old('address', $supplier->address) }}" maxlength="500">
  <label for="notes">Notes</label><textarea id="notes" name="notes" rows="3" maxlength="2000">{{ old('notes', $supplier->notes) }}</textarea>
  <div class="actions"><button class="btn primary">Save</button><a class="btn" href="{{ $back }}">Cancel</a></div>
</form>
@endsection
