@extends('layouts.app')
@section('title', 'Reports')
@section('content')
<div class="page-head"><h1>Reports</h1></div>
@if($vat > 0)<p class="muted">VAT {{ $vat }}% Nigeria</p>@endif

<div class="grid g2">
  @foreach($reports as $key => [$name, $about])
    <div class="card">
      <h2><a href="{{ route('reports.show', $key) }}">{{ $name }}</a></h2>
      <p class="muted">{{ $about }}</p>
      <div class="head-actions">
        <a class="btn primary" href="{{ route('reports.show', $key) }}">Open</a>
        <a class="btn" href="{{ route('reports.print', $key) }}" target="_blank">Print</a>
        @can('reports.export')
          <a class="btn" href="{{ route('reports.pdf', $key) }}">PDF</a>
          <a class="btn" href="{{ route('reports.excel', $key) }}">Excel</a>
        @endcan
      </div>
    </div>
  @endforeach
</div>
<p class="help">From this page, Daily covers today and the others cover this month. Open a report to choose other dates.</p>
@endsection
