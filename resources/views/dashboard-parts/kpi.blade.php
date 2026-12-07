{{-- $icon: money | box | up | debt. $trend: [percent, goodWhenUp] or null. --}}
@php
  $paths = [
      'money' => '<rect x="3" y="6" width="18" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 9v0M18 15v0"/>',
      'box' => '<path d="M12 3l8 4.5v9L12 21l-8-4.5v-9z"/><path d="M4 7.5l8 4.5 8-4.5M12 12v9"/>',
      'up' => '<path d="M3 17l6-6 4 4 8-8"/><path d="M15 7h6v6"/>',
      'debt' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18M7 15h4"/>',
  ];
@endphp
<div class="card kpi">
  <span class="kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $paths[$icon] !!}</svg></span>
  <div>
    <div class="kpi-label">{{ $label }}</div>
    <div class="kpi-figure" data-figure="{{ $figure }}">{{ $value }}</div>
    @if($trend)
      @php [$percent, $goodWhenUp] = $trend; $good = ($percent >= 0) === $goodWhenUp; @endphp
      <div class="kpi-change {{ $good ? 'good' : 'poor' }}">{{ $percent >= 0 ? '▲' : '▼' }} {{ rtrim(rtrim(number_format(abs($percent), 1), '0'), '.') }}% vs last month</div>
    @else
      <div class="kpi-change muted">{{ $note }}</div>
    @endif
  </div>
</div>
