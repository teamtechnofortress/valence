@extends('layouts.app')
@section('title', $expense->exists ? 'Edit Expense' : 'New Expense')
@section('content')
<div class="page-head"><h1>{{ $expense->exists ? 'Edit Expense' : 'New Expense' }}</h1><a class="btn" href="{{ route('expenses.index') }}">Back</a></div>

<form class="card" style="max-width:620px" method="POST" action="{{ $expense->exists ? route('expenses.update', $expense) : route('expenses.store') }}">@csrf
  @if($expense->exists) @method('PUT') @else <input type="hidden" name="token" value="{{ old('token', $token) }}"> @endif
  <div class="grid-2">
    <div><label for="category">Category <span class="req">*</span></label>
      <select id="category" name="category" required><option value="">Choose</option>
        @foreach(\App\Models\Expense::CATEGORIES as $category)<option @selected(old('category', $expense->category) === $category)>{{ $category }}</option>@endforeach</select></div>
    <div><label for="amount">Amount (₦) <span class="req">*</span></label>
      <input type="text" id="amount" name="amount" inputmode="decimal" required maxlength="20" value="{{ old('amount', $expense->exists ? \App\Support\Money::toInput($expense->amount) : '') }}"></div>
    <div><label for="method">Paid by <span class="req">*</span></label>
      <select id="method" name="method" required><option value="">Choose</option>
        @foreach($methods as $method)<option @selected(old('method', $expense->method) === $method)>{{ $method }}</option>@endforeach</select>
      <p class="help">Cash is taken out of the cash register once the Owner approves the expense.</p></div>
    <div><label for="expense_date">Date <span class="req">*</span></label>
      <input type="date" id="expense_date" name="expense_date" required max="{{ $today }}" value="{{ old('expense_date', $expense->expense_date?->toDateString() ?? $today) }}"></div>
    <div><label for="reference">Receipt reference</label><input type="text" id="reference" name="reference" maxlength="100" value="{{ old('reference', $expense->reference) }}"></div>
  </div>
  <label for="note">Note</label><textarea id="note" name="note" rows="3" maxlength="1000">{{ old('note', $expense->note) }}</textarea>
  <div class="actions"><button class="btn primary">{{ $expense->exists ? 'Save Changes' : 'Save Expense' }}</button><a class="btn" href="{{ route('expenses.index') }}">Cancel</a></div>
</form>
@endsection
