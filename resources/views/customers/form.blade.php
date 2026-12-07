@extends('layouts.app')
@section('title', $customer->exists ? 'Edit Customer' : 'Add Customer')
@section('content')
<div class="page-head"><h1>{{ $customer->exists ? 'Edit '.$customer->name : 'Add Customer' }}</h1>
  <a class="btn" href="{{ $customer->exists ? route('customers.show', $customer) : route('customers.index') }}">Back</a></div>
<form class="card" style="max-width:620px" method="POST" action="{{ $customer->exists ? route('customers.update', $customer) : route('customers.store') }}">
  @csrf @if($customer->exists) @method('PUT') @endif
  <div class="grid-2">
    <div><label for="name">Name <span class="req">*</span></label><input type="text" id="name" name="name" value="{{ old('name', $customer->name) }}" maxlength="150" required></div>
    <div><label for="type">Type</label><select id="type" name="type">
      @foreach(\App\Models\Customer::TYPES as $key => $label)<option value="{{ $key }}" @selected(old('type', $customer->type) === $key)>{{ $label }}</option>@endforeach
    </select></div>
    <div><label for="phone">Phone</label><input type="text" id="phone" name="phone" value="{{ old('phone', $customer->phone) }}" placeholder="0803 123 4567"></div>
    <div><label for="email">Email</label><input type="email" id="email" name="email" value="{{ old('email', $customer->email) }}"></div>
  </div>
  <label for="address">Address</label><input type="text" id="address" name="address" value="{{ old('address', $customer->address) }}" maxlength="500">
  <label for="group_id">Group</label>
  <select id="group_id" name="group_id"><option value="">No group</option>
    @foreach($groups as $group)<option value="{{ $group->id }}" @selected(old('group_id', $customer->group_id) == $group->id)>{{ $group->name }}</option>@endforeach
  </select>

  <label for="price_group">Price group</label>
  <select id="price_group" name="price_group">
    @foreach(\App\Models\Customer::PRICE_GROUPS as $key => $label)<option value="{{ $key }}" @selected(old('price_group', $customer->price_group ?? 'wholesale') === $key)>{{ $label }}</option>@endforeach
  </select>
  <p class="help">Wholesale can get the quantity discount. Retail pays the company price.</p>
  <label for="salesman_id">Salesman who serves them</label>
  <select id="salesman_id" name="salesman_id"><option value="">No salesman</option>
    @foreach($salesmen->where('id', '!=', $customer->id) as $salesman)<option value="{{ $salesman->id }}" @selected(old('salesman_id', $customer->salesman_id) == $salesman->id)>{{ $salesman->name }}</option>@endforeach
  </select>
  <p class="help">Their debt is shown under this salesman on the dashboard.@if($salesmen->isEmpty()) To add a salesman, add a customer with Type “Salesman”.@endif</p>

  @if($fields->isNotEmpty())
    <h3 class="form-section">More details</h3>
    @foreach($fields as $field)
      @php $id = 'custom-'.$field->id; $name = "custom[{$field->id}]"; $value = old("custom.{$field->id}", $customer->custom[$field->id] ?? ''); @endphp
      <label for="{{ $id }}">{{ $field->label }} @if($field->is_required)<span class="req">*</span>@endif</label>
      @if($field->type === 'textarea')
        <textarea id="{{ $id }}" name="{{ $name }}" rows="3" @required($field->is_required)>{{ $value }}</textarea>
      @elseif($field->type === 'dropdown' || $field->type === 'yesno')
        <select id="{{ $id }}" name="{{ $name }}" @required($field->is_required)><option value="">—</option>
          @foreach($field->type === 'yesno' ? ['Yes', 'No'] : $field->options as $option)<option value="{{ $option }}" @selected($value === $option)>{{ $option }}</option>@endforeach
        </select>
      @else
        <input type="{{ ['number' => 'number', 'date' => 'date', 'email' => 'email'][$field->type] ?? 'text' }}" @if($field->type === 'number') step="any" @endif id="{{ $id }}" name="{{ $name }}" value="{{ $value }}" @required($field->is_required)>
      @endif
    @endforeach
  @endif

  <div class="actions"><button class="btn primary">{{ $customer->exists ? 'Save' : 'Add Customer' }}</button></div>
</form>
@endsection
