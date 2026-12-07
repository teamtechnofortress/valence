{{-- Daily sales: one series as a line over a soft area, with a point and a tooltip per day. --}}
@php
  $peak = max($trend);
  $days = count($trend);
  // A round top for the axis: four equal steps of 1, 2, 2.5 or 5 × a power of ten.
  $unit = 10 ** floor(log10(max(1, $peak) / 4));
  $step = collect([1, 2, 2.5, 5, 10])->map(fn ($m) => $m * $unit)->first(fn ($s) => $s * 4 >= $peak);
  $top = $step * 4;
  $short = function ($kobo) {
      $n = $kobo / 100;
      $trim = fn ($v) => rtrim(rtrim(number_format($v, 2), '0'), '.');

      return '₦'.($n >= 1_000_000 ? $trim($n / 1_000_000).'m' : ($n >= 1000 ? $trim($n / 1000).'k' : $trim($n)));
  };
  $points = collect(array_values($trend))->map(fn ($amount, $i) => [$i * 100 + 50, round(100 - $amount * 100 / $top, 2)]);
  $line = $points->map(fn ($p) => $p[0].','.$p[1])->implode(' ');
@endphp
<div class="chart" role="img" aria-label="Daily sales for the last {{ $days }} days. Best day {{ money($peak) }}.">
  <div class="y-axis">@foreach([4, 3, 2, 1, 0] as $n)<span style="top:{{ (4 - $n) * 25 }}%">{{ $short($step * $n) }}</span>@endforeach</div>
  <div class="plot">
    <svg viewBox="0 0 {{ $days * 100 }} 100" preserveAspectRatio="none" aria-hidden="true">
      <defs><linearGradient id="fade" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#c8102e" stop-opacity=".3"/><stop offset="1" stop-color="#c8102e" stop-opacity="0"/></linearGradient></defs>
      @foreach([0, 25, 50, 75, 100] as $y)<line x1="0" x2="{{ $days * 100 }}" y1="{{ $y }}" y2="{{ $y }}" class="gridline"/>@endforeach
      <polygon points="50,100 {{ $line }} {{ $days * 100 - 50 }},100" fill="url(#fade)"/>
      <polyline points="{{ $line }}" class="series"/>
    </svg>
    <div class="trend">
      @foreach($trend as $day => $amount)
        <div class="col {{ $loop->index < 6 ? 'start' : ($loop->remaining < 6 ? 'end' : '') }}" tabindex="0" data-tip="{{ fmt_date($day.' 12:00') }}: {{ money($amount) }}">
          <i style="bottom:{{ round($amount * 100 / $top, 2) }}%"></i>
        </div>
      @endforeach
    </div>
  </div>
  <div class="x-axis">
    @foreach(array_keys($trend) as $i => $day)
      @if($i % 7 === 1)<span style="left:{{ round(($i + 0.5) * 100 / $days, 2) }}%">{{ \Illuminate\Support\Carbon::parse($day)->format('M j') }}</span>@endif
    @endforeach
  </div>
</div>
<details class="small"><summary>Show as a table</summary>
  <table class="mini"><thead><tr><th>Day</th><th class="right">Sales</th></tr></thead><tbody>
    @foreach(array_reverse(array_filter($trend), true) as $day => $amount)
      <tr><td>{{ fmt_date($day.' 12:00') }}</td><td class="right">{{ money($amount) }}</td></tr>
    @endforeach
  </tbody></table></details>
