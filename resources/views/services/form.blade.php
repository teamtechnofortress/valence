@extends('layouts.app')
@php use App\Support\Money; @endphp
@section('title', $service->exists ? 'Edit Service' : 'Add Service')
@section('content')
<div class="page-head"><h1>{{ $service->exists ? 'Edit Service' : 'Add Service' }}</h1>
  <a class="btn" href="{{ route('services.index') }}">Back to services</a></div>
<div class="card" style="max-width:640px">
<form method="POST" action="{{ $service->exists ? route('services.update',$service) : route('services.store') }}">
  @csrf @if($service->exists)@method('PUT')@endif
  <label for="name">Name <span class="req">*</span></label>
  <input type="text" id="name" name="name" value="{{ old('name',$service->name) }}" required>

  <label for="description">Description</label>
  <textarea id="description" name="description" rows="2">{{ old('description',$service->description) }}</textarea>

  <div class="grid-2">
    <div><label for="category_id">Category</label><select id="category_id" name="category_id">
      <option value="">— None —</option>
      @foreach($categories as $c)<option value="{{ $c->id }}" @selected(old('category_id',$service->category_id)==$c->id)>{{ $c->name }}</option>@endforeach
    </select><div class="help">Service-type categories only.</div></div>
    <div><label for="price">Price (₦)</label><input type="text" id="price" name="price" value="{{ old('price', $service->exists ? Money::toInput($service->price) : '') }}" placeholder="0.00"></div>
  </div>

  <label for="status">Status</label>
  <select id="status" name="status">
    <option value="active" @selected(old('status',$service->status ?: 'active')==='active')>Active</option>
    <option value="inactive" @selected(old('status',$service->status)==='inactive')>Inactive</option>
  </select>

  <div class="actions"><button class="btn primary">{{ $service->exists ? 'Save changes' : 'Add service' }}</button>
    <a class="btn" href="{{ route('services.index') }}">Cancel</a></div>
</form>
</div>
@endsection
