@extends('layouts.app')
@section('title', 'Close Register')
@section('content')
<div class="page-head"><h1>Close Register</h1><a class="btn" href="{{ route('registers.index') }}">Back</a></div>
<form class="card" style="max-width:520px" method="POST" action="{{ route('registers.close.store', $register) }}">@csrf
  <p>Count all the cash in the register, including the opening float, and enter the total. You will see the expected figure after you save.</p>
  <label for="counted">Cash counted (₦) <span class="req">*</span></label>
  <input type="text" inputmode="decimal" id="counted" name="counted" value="{{ old('counted') }}" required autofocus autocomplete="off">
  <label class="inline"><input type="checkbox" name="confirm" value="1" required><span>I have counted the cash. This cannot be changed after closing.</span></label>
  <p class="help">What you enter becomes the next opening float.</p>
  <div class="actions"><button class="btn primary">Close Register</button></div>
</form>
@endsection
