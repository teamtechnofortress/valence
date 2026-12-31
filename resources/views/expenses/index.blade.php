@extends('layouts.app')
@section('title', 'Expenses')
@section('content')
@php $value = fn ($key) => $filters[$key] ?? ''; $day = fn ($d) => fmt_date($d->toDateString().' 12:00'); $user = auth()->user(); @endphp
<div class="page-head"><h1>Expenses</h1>
  @can('expenses.create')<div class="head-actions"><a class="btn" href="#import">Import Excel</a><a class="btn primary" href="{{ route('expenses.create') }}">New Expense</a></div>@endcan</div>

<div class="grid g4 stat-cards">
  <div class="card"><div class="stat-label">Total expenses</div><div class="stat" data-figure="total">{{ money($stats['total']) }}</div></div>
  <div class="card"><div class="stat-label">This month</div><div class="stat" data-figure="month">{{ money($stats['month']) }}</div></div>
  <div class="card"><div class="stat-label">Expense records</div><div class="stat" data-figure="records">{{ number_format($stats['records']) }}</div></div>
  <div class="card"><div class="stat-label">Average expense</div><div class="stat" data-figure="average">{{ money($stats['average']) }}</div></div>
</div>

@if($waiting['count'] > 0)
  <div class="banner info" role="status">{{ $waiting['count'] }} {{ \Illuminate\Support\Str::plural('expense', $waiting['count']) }} ({{ money($waiting['amount']) }}) waiting for the Owner to approve.
    They are not counted in the totals, reports or cash register until approved.</div>
@endif

<form class="card filters" method="GET" action="{{ route('expenses.index') }}">
  <div><label for="f-status">Status</label><select id="f-status" name="status"><option value="">All</option>
    @foreach(\App\Models\Expense::STATUSES as $key => $label)<option value="{{ $key }}" @selected($value('status') === $key)>{{ $label }}</option>@endforeach</select></div>
  <div><label for="f-category">Category</label><select id="f-category" name="category"><option value="">All</option>
    @foreach(\App\Models\Expense::CATEGORIES as $category)<option @selected($value('category') === $category)>{{ $category }}</option>@endforeach</select></div>
  <div><label for="f-from">From</label><input type="date" id="f-from" name="from" value="{{ $value('from') }}"></div>
  <div><label for="f-to">To</label><input type="date" id="f-to" name="to" value="{{ $value('to') }}"></div>
  <button class="btn">Filter</button>
  @if($filters)<a class="btn" href="{{ route('expenses.index') }}">Reset</a>@endif
</form>

@if($byCategory->isNotEmpty())
<div class="card table-scroll" style="max-width:620px">
  <h2>By category</h2>
  <table data-table="by-category">
    <thead><tr><th>Category</th><th class="right">Records</th><th class="right">Total</th></tr></thead>
    <tbody>
    @foreach($byCategory as $row)
      <tr><td>{{ $row->category }}</td><td class="right">{{ number_format($row->records) }}</td><td class="right">{{ money($row->total) }}</td></tr>
    @endforeach
      <tr><td><b>Total</b></td><td class="right"><b>{{ number_format($stats['records']) }}</b></td><td class="right"><b>{{ money($stats['total']) }}</b></td></tr>
    </tbody>
  </table>
</div>
@endif

<div class="card table-scroll credit-list">
  <table data-table="expenses">
    <thead><tr><th>Date</th><th>Category</th><th>Note</th><th>Paid by</th><th>Recorded by</th><th>Status</th><th class="right">Amount</th><th></th></tr></thead>
    <tbody>
    @forelse($expenses as $expense)
      <tr>
        <td>{{ $day($expense->expense_date) }}</td>
        <td>{{ $expense->category }}</td>
        <td>{{ $expense->note ?? '—' }}@if($expense->reference)<div class="small muted">Receipt {{ $expense->reference }}</div>@endif</td>
        <td>{{ $expense->method ?? '—' }}</td>
        <td>{{ $expense->user->name }}</td>
        <td><span class="badge {{ ['pending' => 'plan', 'approved' => 'ok', 'rejected' => 'bad'][$expense->status] }}">{{ \App\Models\Expense::STATUSES[$expense->status] }}</span>
          @if($expense->status !== 'pending' && $expense->decider)<div class="small muted">by {{ $expense->decider->name }}</div>@endif</td>
        <td class="right">{{ money($expense->amount) }}</td>
        <td class="right">
          @if($user->isOwner() && $expense->status === 'pending')
            <form method="POST" action="{{ route('expenses.approve', $expense) }}" style="display:inline">@csrf<button class="btn sm primary">Approve</button></form>
            <form method="POST" action="{{ route('expenses.reject', $expense) }}" style="display:inline" onsubmit="return confirm('Reject this expense of {{ money($expense->amount) }}?')">@csrf<button class="btn sm">Reject</button></form>
          @endif
          @if($user->hasPermission('expenses.edit'))<a class="btn sm" href="{{ route('expenses.edit', $expense) }}">Edit</a>@endif
          @if($user->hasPermission('expenses.delete'))
            <form method="POST" action="{{ route('expenses.destroy', $expense) }}" style="display:inline" onsubmit="return confirm('Delete this expense of {{ money($expense->amount) }}?')">@csrf @method('DELETE')<button class="btn sm">Delete</button></form>
          @endif
        </td>
      </tr>
    @empty
      <tr><td colspan="8" class="muted" style="text-align:center;padding:24px">{{ $filters ? 'No expenses match.' : 'No expenses yet.' }}</td></tr>
    @endforelse
    </tbody>
  </table>
  @if($expenses->hasPages())
  <div class="pager">
    <span class="muted small">{{ $expenses->firstItem() }}–{{ $expenses->lastItem() }} of {{ $expenses->total() }}</span>
    @if($expenses->previousPageUrl())<a class="btn sm" href="{{ $expenses->previousPageUrl() }}">Previous</a>@endif
    @if($expenses->nextPageUrl())<a class="btn sm" href="{{ $expenses->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
</div>

@can('expenses.create')
<div class="card" style="max-width:620px" id="import">
  <h2>Import from Excel</h2>
  <p class="muted"><b>Date</b>, <b>Category</b> and <b>Amount</b> are required; Paid by, Note and Reference are optional; imported rows do not change the cash register. Dates are day first. A row already on file is skipped.
    <a href="{{ route('expenses.import.template') }}">Download the template</a>.</p>
  <form method="POST" action="{{ route('expenses.import') }}" enctype="multipart/form-data">@csrf
    <input type="file" name="file" accept=".xlsx,.csv" required>
    <div class="actions"><button class="btn">Import Excel</button></div>
  </form>
</div>
@endcan
@endsection
