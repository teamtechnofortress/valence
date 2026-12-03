@php $authed = auth()->check(); @endphp
@extends($authed ? 'layouts.app' : 'layouts.guest')
@section('title', 'Access denied')
@section('heading', 'Access denied')
@section('content')
<div class="{{ $authed ? 'card' : '' }}">
  @if($authed)<h1>Access denied</h1>@endif
  <p>{{ $exception->getMessage() ?: 'Your role does not have permission to do that.' }}</p>
  <a class="btn" href="{{ $authed ? route('home') : route('login') }}">Go back</a>
</div>
@endsection
