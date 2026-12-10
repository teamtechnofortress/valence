@extends('layouts.app')
@section('title', $title)
@section('content')
@php $value = fn ($key) => $filters[$key] ?? ''; $query = ['report' => $report] + $filters; @endphp
<div class="page-head">
  <h1>{{ $title }}</h1>
  <div class="head-actions">
    <a class="btn" href="{{ route('reports.index') }}">All reports</a>
    <a class="btn" href="{{ route('reports.print', $query) }}" target="_blank">Print</a>
    @can('reports.export')
      <a class="btn" href="{{ route('reports.pdf', $query) }}">PDF</a>
      <a class="btn primary" href="{{ route('reports.excel', $query) }}">Excel</a>
    @endcan
  </div>
</div>

<form class="card filters" method="GET" action="{{ route('reports.show', $report) }}">
  <div><label for="f-from">From</label><input type="date" id="f-from" name="from" value="{{ $value('from') }}"></div>
  <div><label for="f-to">To</label><input type="date" id="f-to" name="to" value="{{ $value('to') }}"></div>
  @if($report === 'sales')
    <div><label for="f-status">Payment status</label><select id="f-status" name="status"><option value="">All</option>
      @foreach($statuses as $key => $label)<option value="{{ $key }}" @selected($value('status') === $key)>{{ $label }}</option>@endforeach</select></div>
    <div><label for="f-method">Payment method</label><select id="f-method" name="method"><option value="">All</option>
      @foreach($methods as $method)<option @selected($value('method') === $method)>{{ $method }}</option>@endforeach</select></div>
  @elseif($report === 'purchases')
    <div><label for="f-supplier">Supplier</label><select id="f-supplier" name="supplier"><option value="">All</option>
      @foreach($suppliers as $s)<option value="{{ $s->id }}" @selected($value('supplier') === (string) $s->id)>{{ $s->name }}</option>@endforeach</select></div>
    <div><label for="f-status">Payment status</label><select id="f-status" name="status"><option value="">All</option>
      @foreach($statuses as $key => $label)<option value="{{ $key }}" @selected($value('status') === $key)>{{ $label }}</option>@endforeach</select></div>
  @elseif($report === 'salesmen')
    <div><label for="f-salesman">Salesman</label><select id="f-salesman" name="salesman"><option value="">All salesmen</option>
      @foreach($salesmen as $s)<option value="{{ $s->id }}" @selected($value('salesman') === (string) $s->id)>{{ $s->name }}</option>@endforeach</select></div>
  @elseif($report === 'expenses')
    <div><label for="f-category">Category</label><select id="f-category" name="category"><option value="">All</option>
      @foreach($categories as $category)<option @selected($value('category') === $category)>{{ $category }}</option>@endforeach</select></div>
  @endif
  <button class="btn primary">Apply</button>
  <a class="btn" href="{{ route('reports.show', $report) }}">Reset</a>
</form>

@if($periods)
<div class="tabs">
  @foreach($periods as $label => $dates)
    <a class="tab {{ $value('from') === $dates['from'] && $value('to') === $dates['to'] ? 'active' : '' }}" href="{{ route('reports.show', ['report' => $report] + $dates + array_filter(['salesman' => $value('salesman')])) }}">{{ $label }}</a>
  @endforeach
</div>
@endif

<p class="muted">{{ $period }}@if($ownOnly) · your own sales only @endif</p>
@foreach($notes as $note)<div class="banner info">{{ $note }}</div>@endforeach

<div class="grid g4 stat-cards">
  @foreach($cards as $card)
    <div class="card" data-card="{{ \Illuminate\Support\Str::slug($card['label']) }}">
      <div class="stat-label">{{ $card['label'] }}</div>
      <div class="stat">@include('reports._value', ['value' => $card['value'], 'type' => $card['type']])</div>
      @if($card['note'])<div class="small muted">{{ $card['note'] }}</div>@endif
    </div>
  @endforeach
</div>

@foreach($tables as $table)
  @continue($table['excelOnly'])
  <div class="card table-scroll"><h2>{{ $table['title'] }}</h2>@include('reports._table')</div>
@endforeach

@foreach(collect($tables)->where('excelOnly', true) as $table)<p class="help">The Excel file also has “{{ $table['title'] }}”, line by line.</p>@endforeach
@endsection
