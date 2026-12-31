@extends('layouts.app')
@section('title', 'New Report')
@section('content')
<div class="page-head"><h1>New Report</h1><a class="btn" href="{{ route('escalations.index') }}">Back</a></div>

<div class="banner info">Once sent, a report is kept on record exactly as written. It cannot be edited or deleted, and the date and time it was sent are saved.</div>

<form class="card" style="max-width:720px" method="POST" action="{{ route('escalations.store') }}" enctype="multipart/form-data">@csrf
  <input type="hidden" name="token" value="{{ old('token', $token) }}">
  <label for="title">Title <span class="req">*</span></label>
  <input type="text" id="title" name="title" required maxlength="150" value="{{ old('title') }}" placeholder="e.g. Cartons of Coke missing from the warehouse">
  <div class="grid-2">
    <div><label for="category">Category <span class="req">*</span></label>
      <select id="category" name="category" required><option value="">Choose</option>
        @foreach(\App\Models\Escalation::CATEGORIES as $key => $label)<option value="{{ $key }}" @selected(old('category') === $key)>{{ $label }}</option>@endforeach</select></div>
    <div><label for="priority">Priority <span class="req">*</span></label>
      <select id="priority" name="priority" required><option value="">Choose</option>
        @foreach(\App\Models\Escalation::PRIORITIES as $key => $label)<option value="{{ $key }}" @selected(old('priority') === $key)>{{ $label }}</option>@endforeach</select></div>
    <div><label for="incident_date">Date of Incident <span class="req">*</span></label>
      <input type="date" id="incident_date" name="incident_date" required max="{{ now()->toDateString() }}" value="{{ old('incident_date', now()->toDateString()) }}"></div>
    <div><label for="location">Location / Department <span class="req">*</span></label>
      <select id="location" name="location" required><option value="">Choose</option>
        @foreach(\App\Models\Escalation::LOCATIONS as $place)<option @selected(old('location') === $place)>{{ $place }}</option>@endforeach</select></div>
  </div>
  <label for="description">What happened? <span class="req">*</span></label>
  <textarea id="description" name="description" rows="6" required maxlength="5000" placeholder="Say what you saw, when, which items and how many, and who you have already told.">{{ old('description') }}</textarea>
  <label for="files">Photos or documents (optional)</label>
  <input type="file" id="files" name="files[]" multiple accept=".jpg,.jpeg,.png,.webp,.pdf">
  <p class="help">Up to 5 files, 10 MB each.</p>
  <label style="display:flex;gap:8px;align-items:flex-start;margin-top:10px"><input type="checkbox" name="owner_only" value="1" @checked(old('owner_only')) style="width:auto;margin-top:3px">
    <span>Only the Owner can read this report<span class="help" style="display:block">Tick this if the report is about the Manager or is private. The Manager will not see it.</span></span></label>
  <div class="actions"><button class="btn primary">Send Report</button><a class="btn" href="{{ route('escalations.index') }}">Cancel</a></div>
</form>
@endsection
