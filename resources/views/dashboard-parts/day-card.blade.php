{{-- One of today's figures with what makes it up. $card comes from DaySummary. --}}
<div class="card day-card">
  <div class="kpi-label">{{ $card['title'] }}</div>
  <div class="kpi-figure" data-figure="day-{{ $card['key'] }}">{{ money($card['value']) }}</div>
  <div class="small muted">{{ $card['note'] }}</div>
  @if($card['rows'])
    <ul class="day-rows" tabindex="0">
      @foreach($card['rows'] as $row)
        <li><span>{{ $row['name'] }}@if($row['detail'])<small>{{ $row['detail'] }}</small>@endif</span><b>{{ money($row['value']) }}</b></li>
      @endforeach
    </ul>
  @else
    <p class="small muted day-none">{{ $card['empty'] }}</p>
  @endif
  <a class="small" href="{{ route($card['route'], $card['params'] ?? []) }}">Open →</a>
</div>
