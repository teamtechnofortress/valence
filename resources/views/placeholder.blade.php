@extends('layouts.app')
@section('title', $title)
@section('content')
<div class="page-head"><h1>{{ $title }}</h1></div>
<div class="card"><p><b>Not built yet.</b> This module is planned for <b>{{ $phase }}</b>.</p>
  <p class="muted">You can see this page because your role has the permission for it — roles without it get a 403 from the server.</p></div>
@endsection
