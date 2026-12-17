@extends('layouts.app')
@php $one = \App\Models\Customer::TYPES[$customer->type]; @endphp
@section('title', ($customer->exists ? 'Edit ' : 'Add ').$one)
@section('content')
<div class="page-head"><h1>{{ $customer->exists ? 'Edit '.$customer->name : 'Add '.$one }}</h1>
  <a class="btn" href="{{ $customer->exists ? route('customers.show', $customer) : route('customers.index') }}">Back</a></div>
<form class="card" style="max-width:620px" method="POST" action="{{ $customer->exists ? route('customers.update', $customer) : route('customers.store') }}">
  @csrf
  @unless($customer->exists)<input type="hidden" name="type" value="{{ $customer->type }}">@endunless @if($customer->exists) @method('PUT') @endif
  <div><label for="name">Name <span class="req">*</span></label><input type="text" id="name" name="name" value="{{ old('name', $customer->name) }}" maxlength="150" required></div>
  <div class="grid-2">
    <div><label for="phone">Phone</label><input type="text" id="phone" name="phone" value="{{ old('phone', $customer->phone) }}" placeholder="0803 123 4567"></div>
    <div><label for="email">Email</label><input type="email" id="email" name="email" value="{{ old('email', $customer->email) }}"></div>
  </div>
  <label for="address">Address</label><input type="text" id="address" name="address" value="{{ old('address', $customer->address) }}" maxlength="500">

  <div class="actions"><button class="btn primary">{{ $customer->exists ? 'Save' : 'Add '.$one }}</button></div>
</form>
@endsection
