@extends('layouts.app')
@section('title', 'Payment Accounts')
@section('content')
<div class="page-head"><h1>Payment Accounts</h1><a class="btn" href="{{ route('invoices.index') }}">Back</a></div>
<div class="banner info" style="max-width:760px">These details are shown on invoices so people know where to pay. Check every account number carefully. Leave an account empty to keep it off invoices.</div>

<form style="max-width:760px" method="POST" action="{{ route('invoices.accounts.update') }}">@csrf @method('PUT')
  @foreach($accounts as $label => $account)
    @php $i = $loop->index; @endphp
    <div class="card">
      <h2>{{ $label }}</h2>
      <label for="name-{{ $i }}">Name on account</label>
      <input type="text" id="name-{{ $i }}" name="accounts[{{ $i }}][name]" value="{{ old("accounts.$i.name", $account['name']) }}" maxlength="100" autocomplete="off">
      <div class="grid-2">
        <div><label for="number-{{ $i }}">Account number</label><input type="text" inputmode="numeric" id="number-{{ $i }}" name="accounts[{{ $i }}][number]" value="{{ old("accounts.$i.number", $account['number']) }}" maxlength="20" autocomplete="off"></div>
        <div><label for="bank-{{ $i }}">Bank name</label><input type="text" id="bank-{{ $i }}" name="accounts[{{ $i }}][bank]" value="{{ old("accounts.$i.bank", $account['bank']) }}" maxlength="100" autocomplete="off"></div>
      </div>
    </div>
  @endforeach
  <div class="actions"><button class="btn primary">Save</button></div>
</form>
@endsection
